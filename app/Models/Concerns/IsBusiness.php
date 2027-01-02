<?php

namespace App\Models\Concerns;

use App\Enums\ActivityType;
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

    /** Conversations, notes and schedules, without the entries the system adds. */
    public function communications(): HasMany
    {
        return $this->activities()->whereIn('type', array_keys(ActivityType::manual()));
    }

    /** The latest meetings that took place, for the profile page. */
    public function recentInteractions(): HasMany
    {
        return $this->communications()->held()->with(['user', 'contacts'])->latest('happened_at')->latest('id')->limit(3);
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
