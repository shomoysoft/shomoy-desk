<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 30)->index();
            $table->string('email')->nullable();
            $table->string('address', 500)->nullable();
            $table->string('source')->default('facebook');
            $table->string('interest')->nullable();
            $table->string('stage')->default('new');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->date('next_follow_up_date')->nullable();

            // Answers from the guided call form.
            $table->string('business_name')->nullable();
            $table->string('business_type')->nullable();
            $table->string('branches')->nullable();
            $table->string('staff_count')->nullable();
            $table->string('software_users')->nullable();
            $table->string('current_process')->nullable();
            $table->string('current_software')->nullable();
            $table->text('problems')->nullable();
            $table->text('required_features')->nullable();
            $table->text('reports_used')->nullable();
            $table->string('budget')->nullable();
            $table->string('deadline')->nullable();
            $table->string('decision_maker')->nullable();
            $table->text('notes')->nullable();
            $table->string('lost_reason')->nullable();

            // Set when the lead becomes a client.
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('converted_at')->nullable();
            $table->timestamps();

            $table->index(['stage', 'next_follow_up_date']);
        });

        // Checklist of papers asked from a lead (cash memo, reports…).
        Schema::create('document_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->dateTime('received_at')->nullable();
            $table->timestamps();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('lead_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->foreignId('lead_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('activities', fn (Blueprint $table) => $table->dropConstrainedForeignId('lead_id'));
        Schema::table('documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('lead_id'));
        Schema::dropIfExists('document_requests');
        Schema::dropIfExists('leads');
    }
};
