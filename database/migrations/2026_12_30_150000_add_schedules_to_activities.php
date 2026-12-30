<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings and follow-ups are planned on the timeline itself, instead of as tasks.
 *
 * Every open task is copied to a planned follow-up, so no date is forgotten now that tasks have no screen.
 * The tasks themselves, and all questions, requirements and document checklists, stay in the database unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->string('schedule_kind')->nullable()->after('is_planned');
            $table->string('schedule_status')->nullable()->after('schedule_kind');
            // The task a follow-up was copied from.
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
        });

        DB::table('activities')->where('is_planned', true)->update(['schedule_kind' => 'meeting', 'schedule_status' => 'planned']);

        DB::table('tasks')->whereIn('status', ['pending', 'in_progress'])
            // A lost lead has nothing coming up any more.
            ->whereNotExists(fn (Builder $lead) => $lead->from('leads')->whereColumn('leads.id', 'tasks.lead_id')->where('stage', 'lost'))
            // The reminder of a planned meeting: the meeting itself is already on the timeline.
            ->whereNotExists(fn (Builder $meeting) => $meeting->from('activities')->whereColumn('activities.id', 'tasks.activity_id')
                ->where('is_planned', true)->whereColumn('happened_at', 'tasks.due_at'))
            ->eachById(fn (object $task) => DB::transaction(fn () => $this->copyToFollowUp($task)));
    }

    /** Removes the copies; their tasks are still there. Meetings completed or cancelled meanwhile become normal entries. */
    public function down(): void
    {
        DB::table('activities')->whereNotNull('task_id')->where('schedule_status', 'planned')->delete();
        DB::table('activities')->whereIn('schedule_status', ['completed', 'cancelled'])->update(['is_planned' => false]);

        Schema::table('activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('task_id');
            $table->dropColumn(['schedule_kind', 'schedule_status']);
        });
    }

    private function copyToFollowUp(object $task): void
    {
        $id = DB::table('activities')->insertGetId([
            'client_id' => $task->client_id,
            'project_id' => $task->lead_id ? DB::table('leads')->where('id', $task->lead_id)->value('project_id') : null,
            'lead_id' => $task->lead_id,
            'user_id' => $task->created_by,
            // How to get in touch was never written on a task.
            'type' => 'other',
            'is_planned' => true,
            'schedule_kind' => 'follow_up',
            'schedule_status' => 'planned',
            'subject' => $task->title === 'Follow up' ? null : $task->title,
            'agenda' => $task->description,
            'description' => '',
            'happened_at' => $task->due_at,
            'task_id' => $task->id,
            'created_at' => $task->created_at,
            'updated_at' => $task->updated_at,
        ]);

        if ($task->contact_id) {
            DB::table('activity_contact')->insert(['activity_id' => $id, 'contact_id' => $task->contact_id]);
        }

        if ($task->assigned_to) {
            DB::table('activity_user')->insert(['activity_id' => $id, 'user_id' => $task->assigned_to]);
        }
    }
};
