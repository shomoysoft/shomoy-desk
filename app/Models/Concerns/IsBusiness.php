<?php

namespace App\Models\Concerns;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\ScheduleKind;
use App\Enums\ScheduleStatus;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Requirement;
use App\Models\Task;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * What a lead and a client have in common: contacts, interactions and schedules.
 *
 * The contact columns on the lead or client itself are a copy of the primary contact, used by lists, search and PDFs.
 */
trait IsBusiness
{
    /** Which own column holds which detail of the primary contact. @return array<string, string> */
    abstract public static function contactColumns(): array;

    abstract public function businessName(): string;

    /** Folder on the private disk holding uploaded files. */
    abstract public function storageFolder(): string;

    public static function bootIsBusiness(): void
    {
        static::created(fn (self $business) => $business->updatePrimaryContact());

        static::updated(function (self $business) {
            if ($business->wasChanged([...array_keys(static::contactColumns()), 'country'])) {
                $business->updatePrimaryContact();
            }
        });
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function primaryContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'primary_contact_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** Conversations, unanswered calls, notes and schedules, without the entries the system adds. */
    public function communications(): HasMany
    {
        return $this->activities()->whereIn('type', ActivityType::recorded());
    }

    /** Every time we tried to reach them and nobody answered, the newest first. */
    public function unansweredCalls(): HasMany
    {
        return $this->activities()->whereIn('type', ActivityType::unanswered())->with('user')->latest('happened_at')->latest('id');
    }

    /** The unanswered calls since we were last in touch. None means they are not waiting to be called again. */
    public function openUnansweredCalls(): HasMany
    {
        return $this->activities()->unansweredSinceContact();
    }

    public function latestOpenUnansweredCall(): HasOne
    {
        return $this->hasOne(Activity::class)
            ->ofMany(['happened_at' => 'max', 'id' => 'max'], fn (Builder $query) => $query->unansweredSinceContact());
    }

    /**
     * What a list needs to show who does not answer: open_unanswered_calls_count and the latest attempt.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithUnansweredCalls(Builder $query): void
    {
        $query->withCount('openUnansweredCalls')->with('latestOpenUnansweredCall');
    }

    /** Businesses that did not answer the last time we called, whatever their status is. @param  Builder<static>  $query */
    public function scopeNotAnswering(Builder $query): void
    {
        $query->whereHas('openUnansweredCalls');
    }

    /** The latest meetings that took place, for the profile page. */
    public function recentInteractions(): HasMany
    {
        return $this->communications()->held()->whereNotIn('type', ActivityType::unanswered())->with(['user', 'contacts'])->latest('happened_at')->latest('id')->limit(3);
    }

    /** Tasks from before follow-ups were planned on the timeline. They are kept but have no screen. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** Requirements from before the pages were simplified. They are kept and shown read-only. */
    public function requirements(): HasMany
    {
        return $this->hasMany(Requirement::class);
    }

    public function lastContactAt(): ?CarbonInterface
    {
        return $this->activities()->contact()->latest('happened_at')->first()?->happened_at;
    }

    /** The next scheduled meeting. It stays the next one after its time has passed, until it is completed, cancelled or moved. */
    public function nextSchedule(): HasOne
    {
        return $this->hasOne(Activity::class)->ofMany(['happened_at' => 'min', 'id' => 'min'], fn (Builder $query) => $query->planned());
    }

    /** Records worth keeping, so the business must not be deleted. */
    public function hasHistory(): bool
    {
        $isEmptyPlan = fn (Builder $activity) => $activity->planned()->whereNull('subject')->whereNull('agenda');

        return $this->communications()->whereNot($isEmptyPlan)->exists()
            || $this->tasksToKeep()->exists()
            || $this->requirements()->exists()
            || $this->documents()->exists()
            || ($this instanceof Lead && $this->questions()->exists());
    }

    /** The tasks that are part of the history. */
    protected function tasksToKeep(): HasMany
    {
        return $this->tasks();
    }

    /**
     * Schedule a meeting, in whatever way it takes place.
     *
     * @param  array<int, int|string>  $contactIds  Who it is with
     */
    public function planSchedule(ActivityType $method, CarbonInterface $at, ?string $note = null, array $contactIds = []): Activity
    {
        return DB::transaction(function () use ($method, $at, $note, $contactIds) {
            $schedule = $this->activities()->create([
                'type' => $method,
                'is_planned' => true,
                'schedule_kind' => ScheduleKind::forMethod($method),
                'schedule_status' => ScheduleStatus::Planned,
                'agenda' => $note,
                'description' => '',
                'happened_at' => $at,
            ]);
            $schedule->setContacts($contactIds);
            $this->unsetRelation('nextSchedule');

            return $schedule;
        });
    }

    public function setPrimaryContact(Contact $contact): void
    {
        $values = collect(static::contactColumns())->map(fn (string $detail) => $contact->{$detail})->all();

        // A business without a named person uses its own name for the contact; do not copy that back.
        $values = array_filter($values, fn (?string $value, string $column) => $value !== $this->businessName() || filled($this->{$column}), ARRAY_FILTER_USE_BOTH);

        // The phone of a lead cannot be null.
        if ($this instanceof Lead) {
            $values['phone'] ??= '';
        }

        $values['primary_contact_id'] = $contact->getKey();

        // Written straight to the database, so that copying does not start the sync again.
        static::whereKey($this->getKey())->update($values);
        $this->forceFill($values)->syncOriginalAttributes(array_keys($values));
        $this->setRelation('primaryContact', $contact);
    }

    /**
     * Save a conversation that took place. Every one is a new entry, so earlier notes are never overwritten.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $contactIds  Who took part
     */
    public function recordInteraction(array $attributes, array $contactIds = []): Activity
    {
        return DB::transaction(function () use ($attributes, $contactIds) {
            $activity = $this->activities()->create($attributes);
            $activity->setContacts($contactIds);
            $this->unsetRelation('recentInteractions');

            // Talking to a lead again also reopens one that was lost.
            if ($this instanceof Lead && in_array($activity->type, ActivityType::contacts(), true)) {
                $this->update(['stage' => $this->stage->afterTalking()]);
            }

            return $activity;
        });
    }

    /**
     * Keep that nobody answered. This is not contact: only a lead nobody tried before gets another status.
     *
     * @param  ActivityType  $attempt  One of ActivityType::unanswered()
     * @param  CarbonInterface|null  $callAgainAt  Moves the call that was scheduled for today or earlier, or schedules a new one
     */
    public function recordUnansweredCall(ActivityType $attempt, ?CarbonInterface $at = null, ?CarbonInterface $callAgainAt = null): Activity
    {
        return DB::transaction(function () use ($attempt, $at, $callAgainAt) {
            $call = $this->activities()->create(['type' => $attempt, 'description' => 'Nobody answered', 'happened_at' => $at ?? now()]);

            if ($this instanceof Lead && $this->stage === LeadStage::New) {
                $this->update(['stage' => LeadStage::NoResponse]);
            }

            if ($callAgainAt) {
                // A meeting in person or online is another appointment and stays where it is.
                $due = $this->activities()->planned()->whereIn('type', [ActivityType::Call, ActivityType::WhatsApp])
                    ->where('happened_at', '<=', now()->endOfDay())->oldest('happened_at')->first();

                $due
                    ? $due->reschedule($attempt->triedMethod(), $callAgainAt, $due->agenda)
                    : $this->planSchedule($attempt->triedMethod(), $callAgainAt, contactIds: array_filter([$this->primary_contact_id]));
                $this->unsetRelation('nextSchedule');
            }

            return $call;
        });
    }

    /** Bring the primary contact in line with the contact details typed on the lead or client. */
    private function updatePrimaryContact(): void
    {
        $details = collect(static::contactColumns())->mapWithKeys(fn (string $detail, string $column) => [$detail => $this->{$column} ?: null]);
        $primary = $this->primaryContact()->first();

        if (! $primary && $details->filter()->isEmpty()) {
            return;
        }

        if (blank($details['name'])) {
            $isCleared = $this->wasChanged(array_search('name', static::contactColumns(), true));
            $details['name'] = ($isCleared ? $this->businessName() : null) ?: $primary?->name ?? $this->businessName();
        }

        // Someone can have a number from another country than the business, so this is not copied back.
        if (! $primary || $this->wasChanged(['phone', 'country'])) {
            $details['country'] = PhoneNumber::country($this->phone, $this->country) ?? $this->country;
        }

        if ($primary) {
            $primary->update($details->all());
        } else {
            $primary = $this->contacts()->create($details->all());
        }

        $this->setPrimaryContact($primary);
    }
}
