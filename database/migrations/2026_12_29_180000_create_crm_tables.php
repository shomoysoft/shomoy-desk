<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts, interactions, follow-up activities and requirements of a business.
 *
 * A business is a lead until it is converted, then a client. Like files and the timeline, the new records
 * keep their lead and also get the client. A client that still has any of them cannot be deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $this->owner($table);
            $table->string('name');
            $table->string('designation')->nullable();
            $table->string('phone', 30)->nullable()->index();
            $table->string('whatsapp', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('role')->nullable();
            $table->string('preferred_channel')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // One column instead of a flag on each contact, so a business can never have two primary contacts.
        Schema::table('leads', function (Blueprint $table) {
            $table->string('website')->nullable()->after('business_type');
            $table->foreignId('primary_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('company_name');
            $table->string('status')->default('active')->after('business_type')->index();
            $table->foreignId('primary_contact_id')->nullable()->constrained('contacts')->nullOnDelete();
        });

        // The timeline already holds the conversations; these complete an interaction record.
        Schema::table('activities', function (Blueprint $table) {
            $table->string('direction')->nullable()->after('type');
            $table->string('subject')->nullable()->after('direction');
            $table->text('our_questions')->nullable()->after('client_notes');
            $table->text('decisions')->nullable()->after('our_questions');
        });

        Schema::create('activity_contact', function (Blueprint $table) {
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->primary(['activity_id', 'contact_id']);
        });

        // Called "Activities" on screen; the activities table is the timeline.
        Schema::create('tasks', function (Blueprint $table) {
            $this->owner($table);
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('due_at');
            $table->string('priority')->default('medium');
            $table->string('status')->default('pending');
            $table->text('completion_notes')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'due_at']);
        });

        Schema::create('requirements', function (Blueprint $table) {
            $this->owner($table);
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('activity_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('category')->nullable();
            $table->string('priority')->default('medium');
            $table->string('status')->default('new');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Set for files attached to an interaction.
        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('activity_id')->nullable()->after('lead_id')->constrained()->nullOnDelete();
        });
    }

    /** Loses the contacts, activities and requirements; name, phone and email of the primary contact stay on the lead or client. */
    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('activity_id'));
        Schema::dropIfExists('requirements');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('activity_contact');
        Schema::table('activities', fn (Blueprint $table) => $table->dropColumn(['direction', 'subject', 'our_questions', 'decisions']));

        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_contact_id');
            $table->dropIndex(['status']);
            $table->dropColumn(['business_type', 'status']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_contact_id');
            $table->dropColumn('website');
        });

        Schema::dropIfExists('contacts');
    }

    private function owner(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('client_id')->nullable()->constrained()->restrictOnDelete();
        $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
    }
};
