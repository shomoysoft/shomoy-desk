<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\TaskStatus;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\User;
use App\Services\LeadConverter;
use Carbon\CarbonInterface;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class MeetingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 10:00:00');
        $this->user = User::factory()->withPermissions(['leads' => ['view', 'create', 'edit']])->create();
        $this->actingAs($this->user);
    }

    private function meeting(Lead $lead, ?CarbonInterface $at = null): Activity
    {
        return $lead->planMeeting(ActivityType::Meeting, 'Demo', $at ?? now()->addDays(2), 'Show stock', [$lead->primary_contact_id], remind: $this->user);
    }

    private function interactions(Lead|Client $business): Testable
    {
        return Livewire::test(InteractionsRelationManager::class, [
            'ownerRecord' => $business->fresh(),
            'pageClass' => $business instanceof Lead ? ViewLead::class : ViewClient::class,
        ]);
    }

    public function test_a_meeting_is_planned_with_a_reminder_and_does_not_count_as_contact(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->mountAction('planMeeting')
            ->fillForm(['subject' => 'Demo', 'type' => 'online_meeting', 'happened_at' => '2027-01-12 15:00:00', 'agenda' => 'Show stock'])
            ->callAction(TestAction::make('addOpenQuestions')->schemaComponent('agenda'))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $meeting = $lead->communications()->sole();
        $this->assertSame([true, ActivityType::OnlineMeeting, "Show stock\n• {$question->text}"], [$meeting->is_planned, $meeting->type, $meeting->agenda]);
        $this->assertSame([[$lead->primary_contact_id], [$this->user->id]], [$meeting->contacts->modelKeys(), $meeting->staff->modelKeys()]);

        $task = $lead->tasks()->sole();
        $this->assertSame(['Meeting: Demo', '2027-01-12 15:00:00', $this->user->id], [$task->title, $task->due_at->toDateTimeString(), $task->assigned_to]);

        $this->assertSame(LeadStage::MeetingScheduled, $lead->refresh()->stage);
        $this->assertNull($lead->lastContactAt());
        Livewire::test(ListLeads::class)->assertTableColumnStateSet('last_contact_at', null, $lead);
    }

    public function test_a_meeting_needs_a_future_date_and_colleagues_who_can_open_the_lead(): void
    {
        $lead = Lead::factory()->create();
        $outsider = User::factory()->withPermissions(['leads' => ['view']])->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('planMeeting', data: ['subject' => 'Demo', 'happened_at' => '2027-01-09 15:00:00', 'staff_ids' => [$outsider->id]])
            ->assertHasFormErrors(['happened_at', 'staff_ids.0']);

        $this->assertSame(0, $lead->communications()->count());
    }

    public function test_the_meeting_and_its_reminder_move_together(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $other = $lead->tasks()->create(['title' => 'Prepare the demo', 'due_at' => now()->addDay(), 'activity_id' => $meeting->id]);

        $this->interactions($lead)
            ->callAction(TestAction::make('edit')->table($meeting), data: ['happened_at' => '2027-01-15 11:00:00'])
            ->assertHasNoFormErrors();
        $reminder = $lead->tasks()->where('title', 'Meeting: Demo')->sole();
        $this->assertSame('2027-01-15 11:00:00', $reminder->due_at->toDateTimeString());
        $this->assertSame('2027-01-11 10:00:00', $other->refresh()->due_at->toDateTimeString());

        $reminder->update(['due_at' => '2027-01-16 12:00:00']);
        $this->assertSame('2027-01-16 12:00:00', $meeting->refresh()->happened_at->toDateTimeString());
    }

    public function test_recording_the_result_makes_it_a_normal_interaction(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $this->travelTo($meeting->happened_at->copy()->addHours(3));
        $this->assertSame('Result missing', $meeting->plannedStatus());

        $this->interactions($lead)
            ->callAction(TestAction::make('recordResult')->table($meeting), data: ['description' => 'Liked the demo', 'next_action' => 'Send price', 'follow_up_date' => '2027-01-14', 'stage' => 'interested'])
            ->assertHasNoFormErrors();

        $meeting->refresh();
        $this->assertSame([false, 'Demo', 'Liked the demo', 'Show stock'], [$meeting->is_planned, $meeting->subject, $meeting->description, $meeting->agenda]);
        $this->assertTrue($lead->lastContactAt()->equalTo('2027-01-12 10:00:00'));
        $this->assertSame(LeadStage::Interested, $lead->refresh()->stage);
        $this->assertSame(
            [['Meeting: Demo', TaskStatus::Completed], ['Send price', TaskStatus::Pending]],
            $lead->tasks()->oldest('id')->get()->map(fn ($task) => [$task->title, $task->status])->all(),
        );
        $this->interactions($lead)->assertActionHidden(TestAction::make('recordResult')->table($meeting));

        // A second tab that still shows the meeting as planned must not replace the notes.
        $this->assertThrows(fn () => $lead->logContact(ActivityType::Meeting, 'Overwritten', meeting: $meeting), ModelNotFoundException::class);
        $this->assertSame('Liked the demo', $meeting->refresh()->description);
    }

    public function test_finishing_the_reminder_task_records_the_result(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);

        Livewire::test(ListTasks::class)
            ->callAction(TestAction::make('complete')->table($lead->tasks()->sole()), data: ['completion_notes' => 'Went well'])
            ->assertHasNoFormErrors();

        $this->assertTrue($lead->communications()->sole()->is($meeting));
        $this->assertSame([false, 'Demo', 'Went well'], [$meeting->refresh()->is_planned, $meeting->subject, $meeting->description]);
        $this->assertTrue($meeting->happened_at->equalTo(now()));
        $this->assertSame([$lead->primary_contact_id], $meeting->contacts->modelKeys());
        $this->assertSame(1, $lead->activities()->where('description', 'Task completed: Meeting: Demo')->count());
    }

    public function test_cancelling_removes_the_plan_but_leaves_a_trace(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);

        $this->interactions($lead)->callAction(TestAction::make('cancelMeeting')->table($meeting));

        $this->assertModelMissing($meeting);
        $this->assertSame(TaskStatus::Cancelled, $lead->tasks()->sole()->status);
        $this->assertSame(1, $lead->activities()->where('description', 'like', 'Meeting cancelled: Demo%')->count());
    }

    public function test_a_lost_lead_keeps_the_result_and_drops_other_planned_meetings(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $next = $this->meeting($lead, now()->addWeek());

        $this->interactions($lead)
            ->callAction(TestAction::make('recordResult')->table($meeting), data: ['description' => 'Said no', 'stage' => 'lost', 'cancel_tasks' => true])
            ->assertHasNoFormErrors();

        $this->assertSame('Said no', $meeting->refresh()->description);
        $this->assertModelMissing($next);
        $this->assertSame(0, $lead->tasks()->open()->count());
    }

    public function test_viewers_cannot_change_planned_meetings(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->participants()->attach($viewer);

        $this->actingAs($viewer);
        $this->interactions($lead)
            ->assertCanSeeTableRecords([$meeting])
            ->assertActionHidden(TestAction::make('planMeeting')->table())
            ->assertActionHidden(TestAction::make('recordResult')->table($meeting))
            ->assertActionHidden(TestAction::make('cancelMeeting')->table($meeting))
            ->assertActionHidden(TestAction::make('edit')->table($meeting));
    }

    public function test_a_planned_meeting_can_be_recorded_on_the_client_after_conversion(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $client = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS'])->client;
        $this->assertNull($client->lastContactAt());

        $this->interactions($client)
            ->callAction(TestAction::make('recordResult')->table($meeting), data: ['description' => 'Signed'])
            ->assertHasNoFormErrors();

        $this->assertSame([false, 'Signed'], [$meeting->refresh()->is_planned, $meeting->description]);
        $this->assertSame(TaskStatus::Completed, $client->tasks()->sole()->status);
    }
}
