<?php

namespace App\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable(['company_name', 'contact_person', 'designation', 'phone', 'email', 'address', 'website', 'notes', 'assigned_to'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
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

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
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
    }
}
