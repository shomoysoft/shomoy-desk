<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Small call-form answers that are merged into the wider requirement boxes. */
    private const MERGED = ['branches', 'staff_count', 'software_users', 'current_software', 'reports_used', 'decision_maker'];

    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('whatsapp', 30)->nullable()->after('phone');
            $table->text('business_overview')->nullable()->after('business_type');
            $table->text('current_process')->nullable()->change();
            $table->text('solution_needed')->nullable()->after('problems');
            $table->text('observations')->nullable()->after('deadline');
        });

        // What was discussed is the activity's description; these complete a communication record.
        Schema::table('activities', function (Blueprint $table) {
            $table->text('client_notes')->nullable()->after('description');
            $table->string('next_action', 500)->nullable()->after('client_notes');
            $table->date('follow_up_date')->nullable()->after('next_action');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->string('description', 1000)->nullable()->after('title');
        });

        DB::table('leads')->eachById(fn (object $lead) => DB::table('leads')->where('id', $lead->id)->update($this->mergedAnswers($lead)));
        DB::table('leads')->where('stage', 'documents_received')->update(['stage' => 'requirements_collected']);

        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(self::MERGED));
    }

    /** Loses what was written in the new columns; the old columns come back empty. */
    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            foreach (['branches', 'staff_count', 'software_users', 'current_software', 'decision_maker'] as $column) {
                $table->string($column)->nullable();
            }

            $table->text('reports_used')->nullable();
        });

        // Values the previous version does not know.
        DB::table('leads')->whereIn('stage', ['interested', 'meeting_scheduled', 'follow_up_later'])->update(['stage' => 'contacted']);
        DB::table('leads')->where('stage', 'negotiation')->update(['stage' => 'proposal_sent']);
        DB::table('activities')->where('type', 'online_meeting')->update(['type' => 'meeting']);
        DB::table('activities')->whereIn('type', ['messenger', 'email', 'other'])->update(['type' => 'note']);
        DB::table('documents')
            ->whereIn('category', ['cash_memo', 'client_receipt', 'diary', 'report', 'screenshot', 'business_form'])
            ->update(['category' => 'client_file']);

        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('activities', fn (Blueprint $table) => $table->dropColumn(['client_notes', 'next_action', 'follow_up_date']));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['whatsapp', 'business_overview', 'solution_needed', 'observations']));
    }

    /** @return array<string, string|null> */
    private function mergedAnswers(object $lead): array
    {
        $processes = ['paper' => 'Paper / khata', 'excel' => 'Excel', 'software' => 'Existing software', 'mixed' => 'Mixed'];

        return [
            'business_overview' => $this->lines([
                'Branches' => $lead->branches,
                'Staff' => $lead->staff_count,
                'Software users' => $lead->software_users,
            ]),
            // Text that is not one of the old choices was already merged before a rollback.
            'current_process' => collect([
                isset($processes[$lead->current_process]) ? "Records are kept in: {$processes[$lead->current_process]}" : $lead->current_process,
                $this->lines(['Current software' => $lead->current_software, 'Reports they use or want' => $lead->reports_used]),
            ])->filter()->implode("\n") ?: null,
            'observations' => $this->lines(['Decision maker' => $lead->decision_maker]),
        ];
    }

    /** @param  array<string, string|null>  $answers */
    private function lines(array $answers): ?string
    {
        return collect($answers)->filter(fn (?string $answer) => filled($answer))
            ->map(fn (string $answer, string $label) => "{$label}: {$answer}")
            ->implode("\n") ?: null;
    }
};
