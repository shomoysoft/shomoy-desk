<?php

namespace Tests\Feature;

use App\Enums\LeadCategory;
use App\Enums\LeadStage;
use App\Enums\ScheduleKind;
use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Without a transaction around the test: SQLite rebuilds the table and would clear links to it inside one. */
class ScheduleMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_migration_copies_open_tasks_to_follow_ups_and_changes_no_task(): void
    {
        $user = User::factory()->create();
        $migration = require database_path('migrations/2026_12_30_150000_add_schedules_to_activities.php');
        $migration->down();
        [$lead, $lost] = [Lead::factory()->create(), Lead::factory()->create(['stage' => LeadStage::Lost])];
        $client = Client::factory()->create();
        $due = now()->addDays(3)->startOfMinute();
        $task = fn (array $data) => Task::factory()->create(['client_id' => null, 'due_at' => $due, ...$data]);

        $plain = $task(['lead_id' => $lead->id, 'title' => 'Follow up', 'due_at' => now()->subDay()->startOfMinute()]);
        $detailed = $task(['lead_id' => $lead->id, 'title' => 'Send price', 'description' => 'With discount', 'contact_id' => $lead->primary_contact_id, 'assigned_to' => $user->id]);
        $clients = $task(['client_id' => $client->id, 'title' => 'Visit', 'status' => TaskStatus::InProgress]);
        $task(['lead_id' => $lead->id, 'title' => 'Done', 'status' => TaskStatus::Completed]);
        $task(['lead_id' => $lead->id, 'title' => 'Dropped', 'status' => TaskStatus::Cancelled]);
        $task(['lead_id' => $lost->id, 'title' => 'For a lost lead']);
        $meetingId = DB::table('activities')->insertGetId([
            'lead_id' => $lead->id, 'type' => 'meeting', 'is_planned' => true, 'subject' => 'Demo', 'agenda' => 'Show stock', 'description' => '', 'happened_at' => $due,
        ]);
        $task(['lead_id' => $lead->id, 'title' => 'Meeting: Demo', 'activity_id' => $meetingId]);
        $before = DB::table('tasks')->orderBy('id')->get()->toArray();

        $migration->up();

        $this->assertEquals($before, DB::table('tasks')->orderBy('id')->get()->toArray());
        $meeting = Activity::find($meetingId);
        $this->assertSame([true, ScheduleKind::Meeting, 'Demo'], [$meeting->isPending(), $meeting->schedule_kind, $meeting->title()]);

        $copies = Activity::query()->planned()->whereNotNull('task_id')->get()->keyBy('task_id');
        $this->assertEqualsCanonicalizing([$plain->id, $detailed->id, $clients->id], $copies->keys()->all());
        $this->assertSame([null, 'Planned contact'], [$copies[$plain->id]->subject, $copies[$plain->id]->title()]);
        $copy = $copies[$detailed->id];
        $this->assertSame(['Send price', 'With discount', $lead->id, ScheduleKind::FollowUp], [$copy->subject, $copy->agenda, $copy->lead_id, $copy->schedule_kind]);
        $this->assertTrue($copy->happened_at->equalTo($due));
        $this->assertSame([[$lead->primary_contact_id], [$user->id]], [$copy->contacts->modelKeys(), $copy->staff->modelKeys()]);
        $this->assertSame($client->id, $copies[$clients->id]->client_id);
        $this->assertSame([LeadCategory::Upcoming, LeadCategory::NotContacted], [$lead->fresh()->category(), $lost->fresh()->category()]);

        $migration->down();
        $this->assertSame([1, count($before)], [DB::table('activities')->where('is_planned', true)->count(), Task::count()]);
        $this->assertFalse(Schema::hasColumn('activities', 'task_id'));
        $migration->up();
        $this->assertSame(3, Activity::query()->planned()->whereNotNull('task_id')->count());
    }
}
