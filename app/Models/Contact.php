<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\ContactRole;
use App\Models\Concerns\BelongsToBusiness;
use App\Models\Concerns\CleansPhoneNumbers;
use App\Support\PhoneNumber;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A person we talk to at a lead or client. Someone who left is made inactive, which keeps their conversations. */
#[Fillable([
    'client_id', 'lead_id', 'name', 'designation', 'phone', 'whatsapp', 'email', 'country', 'role', 'preferred_channel', 'is_active', 'notes',
])]
class Contact extends Model
{
    use BelongsToBusiness;
    use CleansPhoneNumbers;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'role' => ContactRole::class,
            'preferred_channel' => ActivityType::class,
            'is_active' => 'boolean',
        ];
    }

    public function interactions(): BelongsToMany
    {
        return $this->belongsToMany(Activity::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(Requirement::class);
    }

    public function primaryOfClients(): HasMany
    {
        return $this->hasMany(Client::class, 'primary_contact_id');
    }

    public function primaryOfLeads(): HasMany
    {
        return $this->hasMany(Lead::class, 'primary_contact_id');
    }

    /**
     * Answers isPrimary() and hasHistory() for a whole list in the query of that list.
     *
     * @param  Builder<Contact>  $query
     */
    public function scopeWithUsage(Builder $query): void
    {
        $query->withExists(['primaryOfClients', 'primaryOfLeads', 'interactions', 'tasks', 'requirements']);
    }

    /** @param  Builder<Contact>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function label(): string
    {
        return $this->name.($this->designation ? " ({$this->designation})" : '').($this->is_active ? '' : ' (inactive)');
    }

    protected function numberCountry(): ?string
    {
        return $this->country ?? ($this->lead ?? $this->client)?->country;
    }

    public function isPrimary(): bool
    {
        return $this->isUsedIn('primaryOfClients') || $this->isUsedIn('primaryOfLeads');
    }

    public function hasHistory(): bool
    {
        return $this->isUsedIn('interactions') || $this->isUsedIn('tasks') || $this->isUsedIn('requirements');
    }

    /** From withUsage() when the contact was loaded with it, otherwise with a query. */
    private function isUsedIn(string $relation): bool
    {
        return (bool) ($this->getAttribute(Str::snake($relation).'_exists') ?? $this->{$relation}()->exists());
    }

    /** The same name with the same phone, WhatsApp number or email. */
    public function isSamePersonAs(Contact $other): bool
    {
        $numbers = fn (Contact $contact) => collect([$contact->phone, $contact->whatsapp])->map(PhoneNumber::key(...))->filter();

        return mb_strtolower($this->name) === mb_strtolower($other->name)
            && ($numbers($this)->intersect($numbers($other))->isNotEmpty()
                || ($this->email && mb_strtolower($this->email) === mb_strtolower((string) $other->email)));
    }

    public function whatsappUrl(): ?string
    {
        $number = $this->whatsapp ?: $this->phone;

        return $number ? PhoneNumber::whatsappUrl($number) : null;
    }

    protected static function booted(): void
    {
        static::saving(function (Contact $contact) {
            $contact->country ??= PhoneNumber::country($contact->phone) ?? PhoneNumber::country($contact->whatsapp) ?? $contact->numberCountry();
        });

        // The first contact of a business is its primary contact.
        static::created(fn (Contact $contact) => collect([$contact->client, $contact->lead])->filter()
            ->reject(fn (Client|Lead $business) => $business->primary_contact_id)
            ->each(fn (Client|Lead $business) => $business->setPrimaryContact($contact)));

        // The lead or client shows a copy of its primary contact.
        static::updated(fn (Contact $contact) => Client::where('primary_contact_id', $contact->id)->get()
            ->concat(Lead::where('primary_contact_id', $contact->id)->get())
            ->each(fn (Client|Lead $business) => $business->setPrimaryContact($contact)));
    }
}
