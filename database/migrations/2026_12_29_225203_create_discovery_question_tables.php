<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The questions of the call guide, so the bank does not start empty. */
    private const STARTERS = [
        ['general', 'What does the business do? How many branches and staff?'],
        ['business_operations', 'How does a normal day work: who writes what, and where?'],
        ['business_operations', 'What goes wrong or takes too much time?'],
        ['technical', 'Are records kept on paper, in Excel or in other software?'],
        ['general', 'Which reports do you use or want?'],
        ['general', 'If this worked well, what would be different?'],
        ['general', 'What is the budget, and when do you need it?'],
        ['general', 'Who makes the final decision?'],
    ];

    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->text('text');
            $table->string('category')->index();
            $table->text('purpose')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // A copy, so changing the bank later does not change what a lead was asked.
        Schema::create('lead_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('question_id')->nullable()->constrained()->nullOnDelete();
            $table->text('text');
            $table->string('category');
            $table->text('purpose')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->string('status')->default('not_asked');
            $table->text('clarification')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_id', 'position']);
        });

        // Every answer is kept; the newest one counts.
        Schema::create('lead_question_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_question_id')->constrained()->restrictOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('clarification')->nullable();
            $table->text('answer');
            $table->text('notes')->nullable();
            $table->dateTime('answered_at');
            $table->timestamps();
        });

        DB::table('questions')->insert(array_map(fn (array $question) => [
            'category' => $question[0], 'text' => $question[1], 'created_at' => now(), 'updated_at' => now(),
        ], self::STARTERS));
    }

    /** Loses the question bank and all prepared questions and answers. */
    public function down(): void
    {
        Schema::dropIfExists('lead_question_answers');
        Schema::dropIfExists('lead_questions');
        Schema::dropIfExists('questions');
    }
};
