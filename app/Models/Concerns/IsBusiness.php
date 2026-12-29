<?php

namespace App\Models\Concerns;

use App\Enums\ActivityType;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Requirement;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * What a lead and a client have in common: contacts, interactions, tasks and requirements.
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
            if ($business->wasChanged(array_keys(static::contactColumns()))) {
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

    /** Conversations and notes, without the entries the system adds. */
    public function communications(): HasMany
    {
        return $this->activities()->whereIn('type', array_keys(ActivityType::manual()));
    }

    /** Follow-up tasks. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(Requirement::class);
    }

    public function lastContactAt(): ?CarbonInterface
    {
        return $this->activities()->held()->whereIn('type', ActivityType::contacts())->latest('happened_at')->first()?->happened_at;
    }

    /** The earliest thing planned, which may already be overdue. */
    public function nextFollowUpAt(): ?CarbonInterface
    {
        return $this->tasks()->open()->oldest('due_at')->first()?->due_at;
    }

    /** Records worth keeping, so the business must not be deleted. */
    public function hasHistory(): bool
    {
        return $this->communications()->exists()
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

    /** Every follow-up is a task, so there is one place to look and one date to change. */
    public function planFollowUp(CarbonInterface $date, ?string $title = null, ?User $assignee = null, ?Activity $interaction = null): Task
    {
        $people = $interaction?->contacts()->get();

        return $this->tasks()->create([
            'title' => mb_substr($title ?: Task::FOLLOW_UP, 0, 255),
            'due_at' => $date->copy()->setTime(23, 59),
            'assigned_to' => $assignee?->id,
            'contact_id' => $people?->count() === 1 ? $people->first()->id : null,
            'activity_id' => $interaction?->id,
        ]);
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
     * Save a conversation with the people who took part and its attachments. A follow-up date becomes a task for the person who wrote it down.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $contactIds
     * @param  array<string, string>  $files  Path on the private disk => original file name
     * @param  Activity|null  $meeting  The planned meeting this is the result of
     * @param  array<int, int|string>|null  $staffIds  Colleagues who took part; null leaves them as they are
     */
    protected function recordInteraction(array $attributes, array $contactIds = [], array $files = [], ?Activity $meeting = null, ?array $staffIds = null): Activity
    {
        return DB::transaction(function () use ($attributes, $contactIds, $files, $meeting, $staffIds) {
            if ($meeting) {
                // Someone else may have recorded the result meanwhile; it must not be overwritten.
                $activity = $this->activities()->planned()->lockForUpdate()->findOrFail($meeting->getKey());
                $activity->reminders()->get()->each->update(['status' => TaskStatus::Completed]);
                $activity->update([...$attributes, 'is_planned' => false, 'user_id' => auth()->id() ?? $activity->user_id]);
            } else {
                $activity = $this->activities()->create($attributes);
            }

            $activity->contacts()->sync($this->contacts()->whereKey($contactIds)->pluck('id'));

            if ($staffIds !== null) {
                $activity->staff()->sync($staffIds);
            }

            $activity->attachFiles($files);

            if ($activity->follow_up_date) {
                $this->planFollowUp($activity->follow_up_date, $activity->next_action ?: 'Follow up: '.$activity->title(), $activity->user, $activity);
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
            $details['name'] = $primary?->name ?? $this->businessName();
        }

        if ($primary) {
            $primary->update($details->all());
        } else {
            $primary = $this->contacts()->create($details->all());
        }

        $this->setPrimaryContact($primary);
    }
}
