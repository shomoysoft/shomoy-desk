<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Support\Country;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** Finds who already has a phone number or email, so the same business is not added twice by colleagues who cannot see each other's leads. */
class KnownContacts
{
    /**
     * Every lead and client with one of these details, also those the current user may not open.
     *
     * @param  array{phone?: string|null, whatsapp?: string|null, email?: string|null}  $details
     * @param  string|null  $country  For numbers without a country code
     * @param  Lead|Client|null  $business  Left out, together with the client or leads that are the same business
     * @param  Lead|Client|Contact|null  $record  What is being edited: the details it already has are not checked again
     * @return Collection<int, Lead|Client>
     */
    public static function owners(array $details, ?string $country = null, Lead|Client|null $business = null, Lead|Client|Contact|null $record = null): Collection
    {
        $keys = static::keys($details, $country)->diff($record ? static::keys($record->only(['phone', 'whatsapp', 'email'])) : []);

        if ($keys->isEmpty()) {
            return collect();
        }

        $contacts = Contact::query()->get(['id', 'lead_id', 'client_id', 'phone', 'whatsapp', 'email'])
            ->filter(fn (Contact $contact) => static::keys($contact->only(['phone', 'whatsapp', 'email']))->intersect($keys)->isNotEmpty());

        $client = $business instanceof Lead ? $business->client_id : $business?->getKey();

        $leads = Lead::with('assignee')
            ->when($business instanceof Lead, fn (Builder $query) => $query->whereKeyNot($business->getKey()))
            ->when($client, fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('client_id')->orWhere('client_id', '!=', $client)))
            ->findMany($contacts->pluck('lead_id')->filter()->unique());

        // A converted lead and its client are the same business.
        $clients = Client::with('assignee')
            ->when($client, fn (Builder $query) => $query->whereKeyNot($client))
            ->findMany($contacts->pluck('client_id')->filter()->unique()->diff($leads->pluck('client_id')));

        return $leads->toBase()->concat($clients);
    }

    /**
     * Just enough to recognise the business. Colleagues who may not open it see this too, so there is no link and nothing
     * they talked about.
     *
     * @param  Collection<int, Lead|Client>  $owners
     */
    public static function describe(Collection $owners): HtmlString
    {
        return new HtmlString($owners->map(function (Lead|Client $owner): string {
            $isLead = $owner instanceof Lead;
            $details = array_filter([
                'Contact person' => $isLead ? $owner->name : $owner->contact_person,
                'Business type' => $owner->business_type,
                'Country' => Country::name($owner->country),
                'Assigned to' => $owner->assignee->name ?? 'Nobody yet',
                'Added' => $owner->created_at?->format('d M Y'),
            ]);

            return '<strong>'.e($owner->businessName()).'</strong> ('.($isLead ? 'lead' : 'client').')<br>'
                .collect($details)->map(fn (string $value, string $label) => "{$label}: ".e($value))->implode('<br>');
        })->implode('<br><br>'));
    }

    /** @param  array<string, string|null>  $details @return Collection<int, string> */
    private static function keys(array $details, ?string $country = null): Collection
    {
        return collect([
            PhoneNumber::international($details['phone'] ?? null, $country),
            PhoneNumber::international($details['whatsapp'] ?? null, $country),
            mb_strtolower(trim($details['email'] ?? '')),
        ])->filter()->unique()->values();
    }
}
