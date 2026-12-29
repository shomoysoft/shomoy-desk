<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/** Turns a lead into a client with a project, handing over requirements, files and history. */
class LeadConverter
{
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
                : Client::create([
                    'company_name' => $data['company_name'],
                    'contact_person' => $current->name,
                    'phone' => $current->phone,
                    'email' => $current->email,
                    'address' => $current->address,
                ]);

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

            Activity::log("Lead converted to client {$client->company_name}, project {$project->code}", lead: $current);

            $lead->refresh();

            return $project;
        });
    }
}
