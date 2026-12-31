<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Project;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Turns a lead into a client with a project, handing over contacts, requirements, files and history. */
class LeadConverter
{
    /**
     * A client we already have, with a contact who has the same phone, WhatsApp number or email.
     *
     * @param  Builder<Client>|null  $among  Look only at these clients
     */
    public static function matchingClient(Lead $lead, ?Builder $among = null): ?Client
    {
        $numbers = collect([$lead->phone, $lead->whatsapp])->map(PhoneNumber::key(...))->filter();
        $email = mb_strtolower((string) $lead->email);

        return ($among ?? Client::query())->with('contacts:id,client_id,phone,whatsapp,email')->oldest('id')->get(['id'])->first(
            fn (Client $client) => $client->contacts->contains(
                fn (Contact $contact) => $numbers->contains(PhoneNumber::key($contact->phone))
                    || $numbers->contains(PhoneNumber::key($contact->whatsapp))
                    || ($email !== '' && mb_strtolower((string) $contact->email) === $email),
            ),
        );
    }

    /**
     * @param  array{client_id?: int|string|null, company_name?: string|null, project_name: string, type?: string|null, total_value?: float|int|string|null}  $data
     */
    public static function convert(Lead $lead, array $data): Project
    {
        return DB::transaction(function () use ($lead, $data) {
            // Lock the row so a double click cannot create two projects.
            $current = Lead::whereKey($lead->getKey())->lockForUpdate()->firstOrFail();

            if ($current->isConverted()) {
                $lead->refresh();

                return $current->project;
            }

            $client = filled($data['client_id'] ?? null)
                ? Client::findOrFail($data['client_id'])
                : tap(new Client([
                    'company_name' => $data['company_name'],
                    'business_type' => $current->business_type,
                    'website' => $current->website,
                    'contact_person' => $current->name ?: null,
                    'designation' => $current->primaryContact?->designation,
                    'phone' => $current->phone ?: null,
                    'email' => $current->email,
                    'country' => $current->country,
                    'address' => $current->address,
                    'notes' => implode("\n", array_filter([
                        $current->whatsapp ? "WhatsApp: {$current->whatsapp}" : null,
                        $current->messenger_url ? "Messenger: {$current->messenger_url}" : null,
                    ])) ?: null,
                    'assigned_to' => $current->assigned_to,
                ])->forceFill(['primary_contact_id' => $current->primary_contact_id]))->save();

            // An existing client stays with its person; one without gets the person of the lead.
            if (! $client->assigned_to && $current->assigned_to) {
                $client->update(['assigned_to' => $current->assigned_to]);
            }

            $project = Project::create([
                'client_id' => $client->id,
                'name' => $data['project_name'],
                'type' => $data['type'] ?? null,
                'status' => $current->stage->toProjectStatus(),
                'total_value' => $data['total_value'] ?? 0,
                'assigned_to' => $current->assigned_to,
                'description' => $current->requirementsSummary() ?: null,
                'notes' => $current->notes,
            ]);

            $current->forceFill([
                'client_id' => $client->id,
                'project_id' => $project->id,
                'converted_at' => now(),
            ])->save();

            $owner = ['client_id' => $client->id, 'project_id' => $project->id];
            $current->documents()->update($owner);
            $current->activities()->update($owner);
            $current->tasks()->update(['client_id' => $client->id]);
            $current->requirements()->update(['client_id' => $client->id]);
            static::handOverContacts($current, $client);

            Activity::log("Lead converted to client {$client->company_name}, project {$project->code}", lead: $current);

            $lead->refresh();

            return $project;
        });
    }

    /** Someone the client already has stays only on the lead, so the client does not list the same person twice. */
    private static function handOverContacts(Lead $lead, Client $client): void
    {
        $known = $client->contacts()->get();

        $lead->contacts()->whereNull('client_id')->get()
            ->reject(fn (Contact $contact) => $known->contains(fn (Contact $other) => $other->isSamePersonAs($contact)))
            ->each(fn (Contact $contact) => $contact->update(['client_id' => $client->id]));

        if (! $client->primary_contact_id && $lead->primaryContact) {
            $client->setPrimaryContact($lead->primaryContact);
        }
    }
}
