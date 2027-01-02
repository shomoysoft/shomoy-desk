<?php

namespace App\Models;

use App\Enums\ClientStatus;
use App\Models\Concerns\CleansPhoneNumbers;
use App\Models\Concerns\IsBusiness;
use App\Models\Concerns\Selectable;
use App\Support\PhoneNumber;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'company_name', 'business_type', 'status', 'contact_person', 'designation', 'phone', 'email', 'country', 'address', 'website', 'notes',
    'assigned_to',
])]
class Client extends Model
{
    use CleansPhoneNumbers;

    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use IsBusiness;
    use Selectable;

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientStatus::class,
        ];
    }

    public static function contactColumns(): array
    {
        return ['contact_person' => 'name', 'designation' => 'designation', 'phone' => 'phone', 'email' => 'email'];
    }

    public function businessName(): string
    {
        return $this->company_name;
    }

    protected function numberCountry(): ?string
    {
        return $this->country;
    }

    public function storageFolder(): string
    {
        return 'clients/'.$this->getKey();
    }

    /** The leads that became this client. */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** One row with the totals of all projects, see Project::scopeSelectTotals(). Null without projects. */
    public function projectTotals(): HasOne
    {
        return $this->hasOne(Project::class)->select('client_id')->selectTotals()->groupBy('client_id');
    }

    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(Payment::class, Project::class);
    }

    public function paymentRequests(): HasManyThrough
    {
        return $this->hasManyThrough(PaymentRequest::class, Project::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Employees see only the clients assigned to them; admins see all.
     *
     * @param  Builder<Client>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->where($this->qualifyColumn('assigned_to'), $user->id);
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->assigned_to === $user->id;
    }

    protected static function booted(): void
    {
        static::saving(fn (Client $client) => $client->country ??= PhoneNumber::country($client->phone));

        // A client added by an employee is theirs, otherwise they could not see it.
        static::creating(function (Client $client) {
            if (auth()->user()?->isAdmin() === false) {
                $client->assigned_to ??= auth()->id();
            }
        });

        static::created(fn (Client $client) => Activity::log(
            "Client {$client->company_name} added",
            client: $client,
        ));

        // The database refuses to delete a client that has tasks or requirements, or people we talked to.
        static::deleting(function (Client $client) {
            // Meetings go with the client anyway; a person named in one cannot be deleted before it.
            $client->activities()->delete();
            $client->contacts()->whereNotNull('lead_id')->update(['client_id' => null]);
            $client->contacts()->delete();
        });
    }
}
