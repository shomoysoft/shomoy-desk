<?php

namespace App\Models;

use App\Enums\ClientStatus;
use App\Models\Concerns\IsBusiness;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'company_name', 'business_type', 'status', 'contact_person', 'designation', 'phone', 'email', 'address', 'website', 'notes',
    'assigned_to',
])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use IsBusiness;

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
     * Record a conversation. A follow-up date becomes an activity for the person who wrote it down.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int|string>  $contactIds
     * @param  array<string, string>  $files  Path on the private disk => original file name
     */
    public function logInteraction(array $attributes, array $contactIds = [], array $files = []): Activity
    {
        return DB::transaction(function () use ($attributes, $contactIds, $files) {
            $interaction = $this->recordInteraction($attributes, $contactIds, $files);

            if ($interaction->follow_up_date) {
                $people = $interaction->contacts()->get();

                $this->tasks()->create([
                    'title' => mb_substr($interaction->next_action ?: 'Follow up: '.$interaction->title(), 0, 255),
                    'due_at' => $interaction->follow_up_date->copy()->setTime(23, 59),
                    'assigned_to' => $interaction->user_id,
                    'contact_id' => $people->count() === 1 ? $people->first()->id : null,
                    'activity_id' => $interaction->id,
                ]);
            }

            return $interaction;
        });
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

        // The database refuses to delete a client that has activities or requirements, or people we talked to.
        static::deleting(function (Client $client) {
            $client->contacts()->whereNotNull('lead_id')->update(['client_id' => null]);
            $client->contacts()->delete();
        });
    }
}
