<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\ScheduleStatus;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Widgets\FollowUps;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadConverter;
use Carbon\CarbonInterface;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 10:00:00');
        $this->actingAs(User::factory()->withPermissions(['leads' => ['view', 'create', 'edit']])->create());
    }

    private function meeting(Lead $lead, ?CarbonInterface $at = null): Activity
    {
        return $lead->planSchedule(ActivityType::OnlineMeeting, $at ?? now()->addDays(2), 'Show stock');
    }

    private function history(Lead|Client $business): Testable
    {
        return Livewire::test(InteractionsRelationManager::class, [
            'ownerRecord' => $business->fresh(),
            'pageClass' => $business instanceof Lead ? ViewLead::class : ViewClient::class,
        ]);
    }

    /** @return array<string, array{string, string, ActivityType, string|null}> */
    public static function plans(): array
    {
        return [
            'meeting on Google Meet' => ['meeting', 'online_meeting', ActivityType::OnlineMeeting, 'Show the demo'],
            'meeting in person' => ['meeting', 'meeting', ActivityType::Meeting, null],
            'follow-up by phone' => ['follow_up', 'call', ActivityType::Call, null],
            'follow-up on WhatsApp' => ['follow_up', 'whatsapp', ActivityType::WhatsApp, 'Ask about the price'],
        ];
    }

    #[DataProvider('plans')]
    public function test_a_planned_contact_puts_the_lead_in_upcoming(string $kind, string $method, ActivityType $type, ?string $note): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('planSchedule', data: ['method' => $method, 'date' => '2027-01-12', 'time' => '15:30', 'agenda' => $note])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated');

        $schedule = $lead->activities()->planned()->sole();
        $this->assertSame([$kind, $type, '2027-01-12 15:30:00', $note], [$schedule->schedule_kind->value, $schedule->type, $schedule->happened_at->toDateTimeString(), $schedule->agenda]);
        $this->assertSame([$lead->id], Lead::upcoming()->pluck('id')->all());
        $this->assertNull($lead->lastContactAt());
        $this->assertSame(0, $lead->tasks()->count());
    }

    public function test_a_plan_needs_a_method_and_a_time_in_the_future(): void
    {
        $lead = Lead::factory()->create();
        $plan = fn (array $data) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('planSchedule', data: $data);

        $plan([])->assertHasFormErrors(['method' => 'required', 'date' => 'required', 'time' => 'required']);
        $plan(['method' => 'email', 'date' => '2027-01-12', 'time' => '15:00'])->assertHasFormErrors(['method']);
        $plan(['method' => 'call', 'date' => '2027-01-09', 'time' => '15:00'])->assertHasFormErrors(['date']);
        $plan(['method' => 'call', 'date' => '2027-01-10', 'time' => '09:00'])->assertHasFormErrors(['time']);
        $this->assertSame(0, $lead->activities()->planned()->count());

        $plan(['method' => 'call', 'date' => '2027-01-10', 'time' => '11:00'])->assertHasNoFormErrors();
    }

    public function test_a_meeting_is_completed_by_writing_its_notes(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead, now()->subDay());
        $write = TestAction::make('completeSchedule')->table($meeting);

        $this->history($lead)->callAction($write, data: ['description' => ''])->assertHasFormErrors(['description' => 'required']);
        $this->assertTrue($meeting->refresh()->isPending());

        $this->history($lead)
            ->callAction($write, data: ['description' => 'Wants stock in KG'])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated')
            ->assertSee(['Show stock', 'Wants stock in KG'])
            ->assertActionHidden($write)
            ->assertActionVisible(TestAction::make('edit')->table($meeting));

        // It never had a title, so correcting the notes does not ask for one.
        $this->history($lead)->callAction(TestAction::make('edit')->table($meeting), data: ['description' => 'Wants stock in KG'])->assertHasNoFormErrors();

        // The same entry holds the plan and the notes.
        $this->assertTrue($lead->communications()->sole()->is($meeting->refresh()));
        $this->assertSame([ScheduleStatus::Completed, 'Show stock', 'Wants stock in KG', '2027-01-09 10:00:00'],
            [$meeting->schedule_status, $meeting->agenda, $meeting->description, $meeting->happened_at->toDateTimeString()]);
        $this->assertSame([LeadStage::Contacted, 0], [$lead->fresh()->stage, Lead::upcoming()->count()]);
        $this->assertTrue($lead->lastContactAt()->equalTo($meeting->happened_at));
    }

    public function test_notes_are_kept_when_a_colleague_closed_the_meeting_meanwhile(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $open = Activity::find($meeting->id);
        $meeting->closeSchedule(ScheduleStatus::Cancelled);

        $open->completeWithNotes(ActivityType::Call, 'Talked anyway');

        $this->assertSame([ScheduleStatus::Cancelled, 'Talked anyway'], [$meeting->refresh()->schedule_status, $lead->communications()->held()->sole()->description]);
    }

    public function test_a_lead_stays_in_upcoming_while_something_else_is_planned(): void
    {
        $lead = Lead::factory()->contacted()->create();
        $first = $this->meeting($lead);
        $second = $this->meeting($lead, now()->addWeek());

        $first->closeSchedule(ScheduleStatus::Completed);

        $this->assertSame([$lead->id], Lead::upcoming()->pluck('id')->all());
        $this->assertTrue($lead->fresh()->nextSchedule->is($second));
    }

    public function test_a_cancelled_schedule_stays_in_the_history(): void
    {
        $lead = Lead::factory()->contacted()->create();
        $meeting = $this->meeting($lead);

        $this->history($lead)->callAction(TestAction::make('cancelSchedule')->table($meeting))->assertCanSeeTableRecords([$meeting]);

        $this->assertSame(ScheduleStatus::Cancelled, $meeting->refresh()->schedule_status);
        $this->assertSame(0, Lead::upcoming()->count());

        // A colleague with an older page open cannot change it any more.
        $meeting->closeSchedule(ScheduleStatus::Completed);
        $meeting->reschedule(ActivityType::Call, now()->addMonth());
        $this->assertSame([ScheduleStatus::Cancelled, '2027-01-12 10:00:00'], [$meeting->refresh()->schedule_status, $meeting->happened_at->toDateTimeString()]);
    }

    public function test_rescheduling_moves_the_same_entry_and_leaves_a_trace(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead, now()->subDay());

        $this->history($lead)
            ->mountAction(TestAction::make('reschedule')->table($meeting))
            ->assertSchemaStateSet(['method' => 'online_meeting', 'agenda' => 'Show stock'])
            ->callMountedAction()
            ->assertHasFormErrors(['date'])
            ->fillForm(['date' => '2027-01-15', 'time' => '11:00'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertTrue($lead->activities()->planned()->sole()->is($meeting));
        $this->assertSame(['2027-01-15 11:00:00', 'Show stock'], [$meeting->refresh()->happened_at->toDateTimeString(), $meeting->agenda]);
        $this->assertSame(1, $lead->activities()->where('description', 'Google Meet moved from 09 Jan 2027, 10:00 AM to 15 Jan 2027, 11:00 AM')->count());
    }

    public function test_the_history_shows_interactions_and_schedules_together(): void
    {
        $lead = Lead::factory()->contacted()->create();
        $meeting = $this->meeting($lead);

        $this->history($lead)
            ->assertCanSeeTableRecords([$meeting, $lead->communications()->held()->sole()], inOrder: true)
            ->assertSeeInOrder(['12 Jan 2027, 10:00 AM', 'Google Meet', 'Planned', 'Show stock', 'Phone Call', 'First call', 'Talked'])
            ->assertSee('meeting-planned')
            ->assertActionHidden(TestAction::make('edit')->table($meeting));
    }

    public function test_meetings_that_are_still_planned_are_listed_above_the_others_newest_first(): void
    {
        $lead = Lead::factory()->create();
        $held = fn (int $days) => $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked', 'happened_at' => now()->subDays($days)]);
        $older = $held(3);
        $passed = $this->meeting($lead, now()->subDays(5));
        $newer = $held(1);
        $soon = $this->meeting($lead, now()->addDay());
        $later = $this->meeting($lead, now()->addWeek());
        $cancelled = $this->meeting($lead, now()->addMonth());
        $cancelled->closeSchedule(ScheduleStatus::Cancelled);

        $this->history($lead)->assertCanSeeTableRecords([$later, $soon, $passed, $cancelled, $newer, $older], inOrder: true);
    }

    public function test_a_meeting_shows_who_it_is_with(): void
    {
        $lead = Lead::factory()->create(['name' => 'Rahim Uddin']);
        $colleague = $lead->contacts()->create(['name' => 'Karim Mia']);
        $planned = $this->meeting($lead);
        $held = $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked'], [$colleague->id]);
        $note = $lead->recordInteraction(['type' => ActivityType::Note, 'description' => 'Internal']);

        $this->history($lead)
            ->assertTableColumnStateSet('contacts.name', ['Rahim Uddin'], $planned)
            ->assertTableColumnStateSet('contacts.name', ['Karim Mia'], $held)
            ->assertTableColumnStateSet('contacts.name', null, $note);
    }

    public function test_the_contact_person_is_chosen_when_scheduling_and_can_be_changed(): void
    {
        $lead = Lead::factory()->create(['name' => 'Rahim Uddin']);
        $manager = $lead->contacts()->create(['name' => 'Karim Mia']);
        $left = $lead->contacts()->create(['name' => 'Former Manager', 'is_active' => false]);
        $data = ['method' => 'call', 'date' => '2027-01-12', 'time' => '15:30'];
        $page = fn () => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]);

        $page()->callAction('planSchedule', data: $data)->assertHasNoFormErrors();
        $meeting = $lead->activities()->planned()->sole();
        $this->assertSame([$lead->primary_contact_id], $meeting->contacts->modelKeys());

        $page()->callAction('planSchedule', data: [...$data, 'contact_ids' => [$left->id]])->assertHasFormErrors(['contact_ids.0']);

        $this->history($lead)
            ->mountAction(TestAction::make('reschedule')->table($meeting))
            ->assertSchemaStateSet(['contact_ids' => [$lead->primary_contact_id]])
            ->fillForm(['contact_ids' => [$manager->id]])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertTableColumnStateSet('contacts.name', ['Karim Mia'], $meeting);

        // Writing the notes keeps the person.
        $this->history($lead)->callAction(TestAction::make('completeSchedule')->table($meeting), data: ['description' => 'Talked']);
        $this->assertSame([$manager->id], $meeting->fresh()->contacts->modelKeys());
    }

    public function test_the_contact_person_of_a_past_meeting_is_chosen_and_can_be_corrected(): void
    {
        $lead = Lead::factory()->create();
        $manager = $lead->contacts()->create(['name' => 'Karim Mia']);

        $this->history($lead)
            ->callAction(TestAction::make('addInteraction')->table(), data: ['subject' => 'Demo', 'description' => 'Talked', 'contact_ids' => [$manager->id]])
            ->assertHasNoFormErrors();
        $meeting = $lead->communications()->sole();
        $this->assertSame([$manager->id], $meeting->contacts->modelKeys());

        $this->history($lead)
            ->callAction(TestAction::make('edit')->table($meeting), data: ['contact_ids' => [$lead->primary_contact_id, $manager->id]])
            ->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing([$lead->primary_contact_id, $manager->id], $meeting->fresh()->contacts->modelKeys());
    }

    public function test_a_lead_or_client_with_only_an_empty_plan_can_still_be_deleted(): void
    {
        foreach ([Lead::factory()->create(), Client::factory()->create()] as $business) {
            $meeting = $business->planSchedule(ActivityType::Call, now()->addDay(), contactIds: [$business->primary_contact_id]);
            $this->assertCount(1, $meeting->contacts);

            $business->delete();

            $this->assertModelMissing($business);
            $this->assertModelMissing($meeting);
        }
    }

    public function test_the_complete_text_of_a_meeting_can_be_copied(): void
    {
        $lead = Lead::factory()->create();
        $notes = "Needs stock & billing\n".str_repeat('Long notes. ', 200).'The end';
        $held = $lead->recordInteraction(['type' => ActivityType::Call, 'subject' => 'First talk', 'description' => $notes]);
        $held->update(['decisions' => 'Send a demo']);
        $planned = $this->meeting($lead);
        $withoutText = $lead->planSchedule(ActivityType::Call, now()->addDay());

        $this->assertSame("First talk\n{$held->type->getLabel()}, 10 Jan 2027, 10:00 AM\n\n{$notes}\n\nDecisions and agreements:\nSend a demo", $held->plainText());
        $this->assertSame("Meeting (Planned), 12 Jan 2027, 10:00 AM\n\nAgenda:\nShow stock", $planned->plainText());

        $this->history($lead)
            ->assertSeeHtml('The end')
            ->assertActionVisible(TestAction::make('copyText')->table($held))
            ->assertActionVisible(TestAction::make('copyText')->table($planned))
            ->assertActionHidden(TestAction::make('copyText')->table($withoutText));
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertSeeHtml('The end');
    }

    public function test_people_can_delete_the_meetings_they_created(): void
    {
        $lead = Lead::factory()->create();
        $planned = $this->meeting($lead);
        $cancelled = $this->meeting($lead);
        $cancelled->closeSchedule(ScheduleStatus::Cancelled);
        $done = $this->meeting($lead);
        $done->completeWithNotes(ActivityType::Call, 'Talked');
        $onDashboard = $this->meeting($lead);

        foreach ([$planned, $cancelled, $done] as $meeting) {
            $this->history($lead)->callAction(TestAction::make('delete')->table($meeting))->assertDispatched('profile-updated');
            $this->assertModelMissing($meeting);
        }

        Livewire::test(FollowUps::class)->callAction(TestAction::make('delete')->table($onDashboard));
        $this->assertModelMissing($onDashboard);
        $this->assertSame(0, Lead::upcoming()->count());
    }

    public function test_deleting_a_meeting_of_a_colleague_needs_the_delete_permission(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $delete = TestAction::make('delete')->table($meeting);

        foreach (['edit' => false, 'delete' => true] as $permission => $allowed) {
            $colleague = User::factory()->withPermissions(['leads' => ['view', $permission]])->create();
            $lead->participants()->attach($colleague);
            $this->actingAs($colleague);

            $allowed
                ? $this->history($lead)->assertActionVisible($delete)
                : $this->history($lead)->assertActionHidden($delete);
        }
    }

    public function test_viewers_cannot_change_schedules(): void
    {
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->participants()->attach($viewer);

        $this->actingAs($viewer);
        $history = $this->history($lead)->assertCanSeeTableRecords([$meeting]);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertActionHidden('planSchedule');
        $dashboard = Livewire::test(FollowUps::class)->assertCanSeeTableRecords([$meeting]);

        foreach (['completeSchedule', 'reschedule', 'cancelSchedule', 'delete'] as $action) {
            $history->assertActionHidden(TestAction::make($action)->table($meeting));
            $dashboard->assertActionHidden(TestAction::make($action)->table($meeting));
        }
    }

    public function test_the_dashboard_lists_planned_contacts_by_date(): void
    {
        $lead = Lead::factory()->create();
        $later = $this->meeting($lead, now()->addMonth());
        $passed = $this->meeting($lead, now()->subDays(2));
        $done = $this->meeting($lead);
        $done->closeSchedule(ScheduleStatus::Completed);
        $foreign = $this->meeting(Lead::factory()->create(['assigned_to' => User::factory()->create()->id]));

        Livewire::test(FollowUps::class)
            ->assertCanSeeTableRecords([$passed, $later], inOrder: true)
            ->assertCanNotSeeTableRecords([$done, $foreign])
            ->assertDontSee('Overdue')
            ->callAction(TestAction::make('completeSchedule')->table($passed), data: ['description' => 'Talked'])
            ->assertCanNotSeeTableRecords([$passed]);
    }

    public function test_a_schedule_stays_with_the_client_after_conversion(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $lead = Lead::factory()->create();
        $meeting = $this->meeting($lead);
        $client = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS'])->client;

        $this->assertTrue($client->nextSchedule->happened_at->equalTo($meeting->happened_at));
        $this->history($client)->callAction(TestAction::make('completeSchedule')->table($meeting), data: ['description' => 'Agreed']);

        $this->assertSame(ScheduleStatus::Completed, $meeting->refresh()->schedule_status);
        $this->assertTrue($client->lastContactAt()->equalTo($meeting->happened_at));
    }
}
