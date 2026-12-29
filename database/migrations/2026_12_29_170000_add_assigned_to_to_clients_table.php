<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
        });

        // Clients that came from a lead go to the person who had the lead.
        DB::table('leads')->whereNotNull('client_id')->whereNotNull('assigned_to')->orderBy('id')->get(['client_id', 'assigned_to'])
            ->each(fn (object $lead) => DB::table('clients')
                ->where('id', $lead->client_id)
                ->whereNull('assigned_to')
                ->update(['assigned_to' => $lead->assigned_to]));
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropConstrainedForeignId('assigned_to'));
    }
};
