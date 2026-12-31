<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** Finds who already has a phone number, so the same business is not added twice by colleagues who cannot see each other's leads. */
class KnownNumbers
{
    /**
     * Every lead and client with one of these numbers, also those the current user may not open.
     *
     * @param  array<int, string|null>  $numbers
     * @param  Lead|null  $lead  The lead that is being edited: the numbers it already has are not checked again
     * @return Collection<int, Lead|Client>
     */
    public static function owners(array $numbers, ?Lead $lead = null): Collection
    {
        $keys = static::keys($numbers)->diff(static::keys([$lead?->phone, $lead?->whatsapp]));

        if ($keys->isEmpty()) {
            return collect();
        }

        $contacts = Contact::query()->get(['id', 'lead_id', 'client_id', 'phone', 'whatsapp'])
            ->filter(fn (Contact $contact) => static::keys([$contact->phone, $contact->whatsapp])->intersect($keys)->isNotEmpty());

        $leads = Lead::with('assignee')->whereKeyNot($lead?->getKey())
            ->findMany($contacts->pluck('lead_id')->filter()->unique());

        // A converted lead and its client are the same business.
        $clients = Client::with('assignee')->whereKeyNot($lead?->client_id)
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
                'Assigned to' => $owner->assignee->name ?? 'Nobody yet',
                'Added' => $owner->created_at?->format('d M Y'),
            ]);

            return '<strong>'.e($owner->businessName()).'</strong> ('.($isLead ? 'lead' : 'client').')<br>'
                .collect($details)->map(fn (string $value, string $label) => "{$label}: ".e($value))->implode('<br>');
        })->implode('<br><br>'));
    }

    /** @param  array<int, string|null>  $numbers @return Collection<int, string> */
    private static function keys(array $numbers): Collection
    {
        return collect($numbers)->map(PhoneNumber::key(...))->filter()->unique()->values();
    }
}
