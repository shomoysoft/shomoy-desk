<?php

namespace App\Models\Concerns;

use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A record of a lead, a client, or a lead that became a client. */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        // What is added to a converted lead also belongs to its client.
        static::creating(function (self $record) {
            if ($record->lead_id && ! $record->client_id) {
                $record->client_id = $record->lead?->client_id;
            }
        });
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function businessName(): string
    {
        return ($this->client ?? $this->lead)?->businessName() ?? '—';
    }

    /** The client or lead this user can open, if any. */
    public function businessFor(User $user): Client|Lead|null
    {
        return collect([$this->client, $this->lead])->filter()->first(fn (Client|Lead $business) => $user->can('view', $business));
    }
}
