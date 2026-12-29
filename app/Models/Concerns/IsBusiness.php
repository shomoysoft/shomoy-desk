<?php

namespace App\Models\Concerns;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Requirement;
use App\Models\Task;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * What a lead and a client have in common: contacts, interactions, activities and requirements.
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

    /** Follow-up activities. */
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
        return $this->activities()->whereIn('type', ActivityType::contacts())->latest('happened_at')->first()?->happened_at;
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
            || $this->tasks()->exists()
            || $this->requirements()->exists()
            || $this->documents()->exists();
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
     * Save a conversation with the people who took part and its attachments.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $contactIds
     * @param  array<string, string>  $files  Path on the private disk => original file name
     */
    protected function recordInteraction(array $attributes, array $contactIds = [], array $files = []): Activity
    {
        return DB::transaction(function () use ($attributes, $contactIds, $files) {
            $activity = $this->activities()->create($attributes);
            $activity->contacts()->sync($this->contacts()->whereKey($contactIds)->pluck('id'));
            $activity->attachFiles($files);

            return $activity;
        });
    }

    /** Bring the primary contact in line with the contact details typed on the lead or client. */
    private function updatePrimaryContact(): void
    {
        $details = collect(static::contactColumns())->mapWithKeys(fn (string $detail, string $column) => [$detail => $this->{$column}]);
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
