<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tasks are now the only follow-ups, so the follow-up date of every open lead becomes a task.
 *
 * The next_follow_up_date column keeps its values but is no longer used.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('leads')->whereNotIn('stage', ['won', 'lost'])->whereNotNull('next_follow_up_date')->eachById(function (object $lead): void {
            $date = Carbon::parse($lead->next_follow_up_date);

            $isPlanned = DB::table('tasks')
                ->where('lead_id', $lead->id)
                ->whereIn('status', ['pending', 'in_progress'])
                ->whereDate('due_at', $date)
                ->exists();

            if ($isPlanned) {
                return;
            }

            $interaction = DB::table('activities')
                ->where('lead_id', $lead->id)
                ->whereDate('follow_up_date', $date)
                ->orderByDesc('happened_at')
                ->orderByDesc('id')
                ->first(['id', 'next_action']);

            DB::table('tasks')->insert([
                'lead_id' => $lead->id,
                'client_id' => $lead->client_id,
                'activity_id' => $interaction?->id,
                'title' => mb_substr($interaction?->next_action ?: 'Follow up', 0, 255),
                'assigned_to' => $lead->assigned_to,
                'due_at' => $date->setTime(23, 59),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    /** Nothing to undo: the old dates were not changed, and the tasks may have been worked on. */
    public function down(): void {}
};
