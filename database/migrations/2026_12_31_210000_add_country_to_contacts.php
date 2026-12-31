<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->char('country', 2)->nullable()->after('email'));

        foreach (DB::table('contacts')->get(['id', 'lead_id', 'client_id', 'phone', 'whatsapp']) as $contact) {
            $country = PhoneNumber::country($contact->phone)
                ?? PhoneNumber::country($contact->whatsapp)
                ?? DB::table('leads')->where('id', $contact->lead_id)->value('country')
                ?? DB::table('clients')->where('id', $contact->client_id)->value('country');

            if ($country) {
                DB::table('contacts')->where('id', $contact->id)->update(['country' => $country]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('country'));
    }
};
