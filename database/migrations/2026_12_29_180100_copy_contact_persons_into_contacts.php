<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Every contact person written on a client or lead becomes its primary contact. The old columns are not touched. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('clients')->whereNull('primary_contact_id')->eachById(function (object $client): void {
            // Without any contact details there is nobody to add.
            if (blank($client->contact_person) && blank($client->phone) && blank($client->email)) {
                return;
            }

            $this->addPrimary('clients', $client, [
                'client_id' => $client->id,
                'name' => $client->contact_person ?: $client->company_name,
                'designation' => $client->designation,
                'phone' => $client->phone,
                'email' => $client->email,
            ]);
        });

        DB::table('leads')->whereNull('primary_contact_id')->eachById(function (object $lead): void {
            $samePerson = $lead->client_id ? DB::table('contacts')
                ->where('client_id', $lead->client_id)
                ->whereNull('lead_id')
                ->where('name', $lead->name)
                ->where('phone', $lead->phone)
                ->first() : null;

            // The client got this person from the lead when it was converted.
            if ($samePerson) {
                DB::table('contacts')->where('id', $samePerson->id)->update([
                    'lead_id' => $lead->id,
                    'whatsapp' => $lead->whatsapp,
                    'email' => $samePerson->email ?: $lead->email,
                ]);
                DB::table('leads')->where('id', $lead->id)->update(['primary_contact_id' => $samePerson->id]);
            } else {
                $this->addPrimary('leads', $lead, [
                    'lead_id' => $lead->id,
                    'client_id' => $lead->client_id,
                    'name' => $lead->name,
                    'phone' => $lead->phone,
                    'whatsapp' => $lead->whatsapp,
                    'email' => $lead->email,
                ]);
            }

            if ($lead->client_id && $lead->business_type) {
                DB::table('clients')->where('id', $lead->client_id)->whereNull('business_type')->update(['business_type' => $lead->business_type]);
            }
        });
    }

    /** Nothing to undo: the contacts table is dropped by the previous migration. */
    public function down(): void {}

    /** @param  array<string, mixed>  $contact */
    private function addPrimary(string $table, object $business, array $contact): void
    {
        DB::transaction(function () use ($table, $business, $contact): void {
            $id = DB::table('contacts')->insertGetId([
                ...$contact,
                'created_at' => $business->created_at,
                'updated_at' => $business->updated_at,
            ]);

            DB::table($table)->where('id', $business->id)->update(['primary_contact_id' => $id]);
        });
    }
};
