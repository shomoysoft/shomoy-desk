<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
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

        $leads = Lead::with(['assignee', 'participants'])->whereKeyNot($lead?->getKey())
            ->findMany($contacts->pluck('lead_id')->filter()->unique());

        // A converted lead and its client are the same business.
        $clients = Client::with('assignee')->whereKeyNot($lead?->client_id)
            ->findMany($contacts->pluck('client_id')->filter()->unique()->diff($leads->pluck('client_id')));

        return $leads->toBase()->concat($clients);
    }

    /**
     * One line for each owner. The user gets no name or link for a business they may not open, only whom to ask.
     *
     * @param  Collection<int, Lead|Client>  $owners
     */
    public static function describe(Collection $owners, User $user): HtmlString
    {
        return new HtmlString($owners->map(function (Lead|Client $owner) use ($user): string {
            $kind = $owner instanceof Lead ? 'lead' : 'client';
            $person = $owner->assignee ? e($owner->assignee->name) : null;

            if ($user->can('view', $owner)) {
                $url = route("filament.admin.resources.{$kind}s.view", ['record' => $owner]);

                return '<a href="'.e($url).'" target="_blank" class="fi-link" style="display: inline; text-decoration: underline">'.e($owner->businessName())."</a> ({$kind}, "
                    .($person ? "assigned to {$person}" : 'not assigned').')';
            }

            return $person
                ? "A {$kind} assigned to {$person}. Talk to them or an admin first."
                : "A {$kind} that is not assigned to anyone. Ask an admin to give it to you.";
        })->implode('<br>'));
    }

    /** @param  array<int, string|null>  $numbers @return Collection<int, string> */
    private static function keys(array $numbers): Collection
    {
        return collect($numbers)->map(PhoneNumber::key(...))->filter()->unique()->values();
    }
}
