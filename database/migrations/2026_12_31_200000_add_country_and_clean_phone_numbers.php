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
        foreach (['leads', 'clients'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->char('country', 2)->nullable()->index()->after('email'));
        }

        // A number that cannot be read stays as it is.
        foreach (['leads' => ['phone', 'whatsapp'], 'contacts' => ['phone', 'whatsapp'], 'clients' => ['phone']] as $table => $columns) {
            foreach (DB::table($table)->get(['id', ...$columns]) as $row) {
                $numbers = array_filter(array_map(fn (string $column) => PhoneNumber::international($row->{$column}), array_combine($columns, $columns)));

                if ($table !== 'contacts' && $numbers) {
                    $numbers['country'] = PhoneNumber::country(reset($numbers));
                }

                if ($numbers) {
                    DB::table($table)->where('id', $row->id)->update($numbers);
                }
            }
        }
    }

    /** The numbers stay in the international style. */
    public function down(): void
    {
        foreach (['leads', 'clients'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropIndex(['country']);
                $blueprint->dropColumn('country');
            });
        }
    }
};
