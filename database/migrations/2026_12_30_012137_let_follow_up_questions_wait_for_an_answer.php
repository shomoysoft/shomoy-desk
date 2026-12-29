<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A question can have several follow-up questions, each waiting for its own answer.
 *
 * A follow-up is a row of lead_question_answers with a clarification; without an answer it is still open.
 * The old column lead_questions.clarification is no longer used and stays as a safety copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_question_answers', function (Blueprint $table) {
            $table->text('answer')->nullable()->change();
            $table->dateTime('answered_at')->nullable()->change();
        });

        DB::table('lead_questions')->whereNotNull('clarification')->where('clarification', '!=', '')
            // MySQL cannot roll this migration back when it fails halfway; running it again must not copy twice.
            ->whereNotExists(fn (Builder $query) => $query->from('lead_question_answers')
                ->whereColumn('lead_question_id', 'lead_questions.id')
                ->whereColumn('lead_question_answers.clarification', 'lead_questions.clarification')
                ->whereNull('answer'))
            ->orderBy('id')->get()
            ->each(fn (object $question) => DB::table('lead_question_answers')->insert([
                'lead_question_id' => $question->id,
                'clarification' => $question->clarification,
                'created_at' => $question->updated_at,
                'updated_at' => $question->updated_at,
            ]));
    }

    /** Loses the follow-up questions without an answer; the old column still has those from before this migration. */
    public function down(): void
    {
        DB::table('lead_question_answers')->whereNull('answer')->delete();

        Schema::table('lead_question_answers', function (Blueprint $table) {
            $table->text('answer')->nullable(false)->change();
            $table->dateTime('answered_at')->nullable(false)->change();
        });
    }
};
