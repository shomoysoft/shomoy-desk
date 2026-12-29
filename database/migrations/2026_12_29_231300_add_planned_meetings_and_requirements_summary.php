<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEAD_COLUMNS = ['products_services', 'current_tools', 'business_rules', 'technical_notes'];

    public function up(): void
    {
        // A planned meeting is an interaction that did not happen yet.
        Schema::table('activities', function (Blueprint $table) {
            $table->boolean('is_planned')->default(false)->after('type');
            $table->text('agenda')->nullable()->after('subject');
        });

        // The colleagues who take part; the contacts of the business are in activity_contact.
        Schema::create('activity_user', function (Blueprint $table) {
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['activity_id', 'user_id']);
        });

        Schema::table('leads', function (Blueprint $table) {
            foreach (self::LEAD_COLUMNS as $column) {
                $table->text($column)->nullable();
            }
        });

        Schema::table('requirements', function (Blueprint $table) {
            $table->foreignId('lead_question_id')->nullable()->after('activity_id')->constrained()->nullOnDelete();
        });
    }

    /** Loses what was written in the new columns. Planned meetings become normal interactions. */
    public function down(): void
    {
        Schema::table('requirements', fn (Blueprint $table) => $table->dropConstrainedForeignId('lead_question_id'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(self::LEAD_COLUMNS));
        Schema::dropIfExists('activity_user');
        Schema::table('activities', fn (Blueprint $table) => $table->dropColumn(['is_planned', 'agenda']));
    }
};
