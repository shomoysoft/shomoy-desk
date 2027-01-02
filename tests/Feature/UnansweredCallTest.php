<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\CallLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UnansweredCallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 10:00:00');
        $permissions = ['view', 'create', 'edit'];
        $this->actingAs(User::factory()->withPermissions(['leads' => $permissions, 'clients' => $permissions])->create(['name' => 'Rahim Uddin']));
    }

    public function test_an_unanswered_call_keeps_the_time_the_medium_and_the_caller(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('noAnswer', data: ['type' => 'missed_whatsapp', 'happened_at' => '2027-01-09 16:30'])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated');

        $call = $lead->unansweredCalls()->sole();
        $this->assertSame([ActivityType::MissedWhatsApp, '2027-01-09 16:30:00', auth()->id()], [$call->type, $call->happened_at->toDateTimeString(), $call->user_id]);
        $this->assertSame(LeadStage::NoResponse, $lead->refresh()->stage);
        $this->assertNull($lead->lastContactAt());
        $this->assertSame(0, $lead->activities()->planned()->count());
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['Calls without an answer', '1 time since the last contact', '09 Jan 2027, 04:30 PM · WhatsApp · Rahim Uddin']);
    }

    public function test_an_unanswered_call_is_recorded_on_a_client(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('noAnswer', data: [])
            ->assertHasNoFormErrors()
            ->assertSee('10 Jan 2027, 10:00 AM · Phone Call · Rahim Uddin');

        $this->assertSame(ActivityType::MissedCall, $client->unansweredCalls()->sole()->type);
    }

    public function test_an_unanswered_call_does_not_change_a_status_that_was_already_set(): void
    {
        $lead = Lead::factory()->create(['stage' => LeadStage::ProposalSent]);

        $lead->recordUnansweredCall(ActivityType::MissedCall);

        $this->assertSame(LeadStage::ProposalSent, $lead->fresh()->stage);
    }

    public function test_the_count_starts_again_after_they_answer_and_the_history_stays(): void
    {
        $lead = Lead::factory()->create();
        $lead->recordUnansweredCall(ActivityType::MissedCall, now()->subDays(3));
        $lead->recordUnansweredCall(ActivityType::MissedCall, now()->subDays(2));
        $this->assertSame(2, $lead->openUnansweredCalls()->count());

        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Wants a demo', 'happened_at' => now()->subDay()]);
        $this->assertSame(0, $lead->openUnansweredCalls()->count());
        $this->assertSame(LeadStage::Contacted, $lead->fresh()->stage);

        $lead->recordUnansweredCall(ActivityType::MissedWhatsApp);
        $this->assertSame([1, 3], [$lead->openUnansweredCalls()->count(), $lead->unansweredCalls()->count()]);
        // The notes in the list stay those of the last talk.
        $this->assertSame('Wants a demo', $lead->latestCommunication->description);
        $this->assertSame(['Wants a demo'], $lead->recentInteractions->pluck('description')->all());
    }

    public function test_the_lead_list_shows_who_does_not_answer_with_the_most_attempts_first(): void
    {
        [$once, $twice, $answered, $planned] = Lead::factory()->count(4)->create()->all();
        $once->recordUnansweredCall(ActivityType::MissedCall, now()->subHour());
        $twice->recordUnansweredCall(ActivityType::MissedCall, now()->subHours(3));
        $twice->recordUnansweredCall(ActivityType::MissedWhatsApp, now()->subHours(2));
        $answered->recordUnansweredCall(ActivityType::MissedCall, now()->subHour());
        $answered->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked']);
        // A talk that is only scheduled is not an answer.
        $once->planSchedule(ActivityType::Call, now()->addDay());
        $planned->planSchedule(ActivityType::Call, now()->addDay());

        Livewire::test(ListLeads::class, ['activeTab' => 'not_answering'])
            ->assertCanSeeTableRecords([$twice, $once], inOrder: true)
            ->assertCanNotSeeTableRecords([$answered, $planned])
            ->assertTableColumnStateSet('open_unanswered_calls_count', '2 times', $twice)
            ->assertTableColumnHasDescription('open_unanswered_calls_count', '10 Jan, 08:00 AM, WhatsApp', $twice);
    }

    public function test_an_employee_sees_only_their_own_clients_that_do_not_answer(): void
    {
        [$own, $quiet] = Client::factory()->count(2)->create()->all();
        $foreign = Client::factory()->create(['assigned_to' => User::factory()->create()->id]);
        $own->recordUnansweredCall(ActivityType::MissedCall);
        $foreign->recordUnansweredCall(ActivityType::MissedCall);

        $list = Livewire::test(ListClients::class, ['activeTab' => 'not_answering'])
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$quiet, $foreign]);

        $this->assertSame('1', $list->instance()->getTabs()['not_answering']->getBadge());
    }

    public function test_it_can_be_recorded_from_the_list(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ListLeads::class)
            ->callAction(TestAction::make('noAnswer')->table($lead), data: ['type' => 'missed_call'])
            ->assertHasNoFormErrors();

        $this->assertSame(1, $lead->unansweredCalls()->count());
    }

    public function test_calling_again_moves_the_call_that_was_due_today(): void
    {
        $lead = Lead::factory()->create();
        $due = $lead->planSchedule(ActivityType::Call, now()->subHour(), 'Ask about the budget');

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('noAnswer', data: ['type' => 'missed_call', 'date' => '2027-01-12', 'time' => '15:30'])
            ->assertHasNoFormErrors();

        $next = $lead->activities()->planned()->sole();
        $this->assertTrue($next->is($due));
        $this->assertSame(['2027-01-12 15:30:00', 'Ask about the budget'], [$next->happened_at->toDateTimeString(), $next->agenda]);
    }

    public function test_calling_again_leaves_other_meetings_where_they_are(): void
    {
        $lead = Lead::factory()->create();
        $demo = $lead->planSchedule(ActivityType::OnlineMeeting, now()->addHours(5));

        $lead->recordUnansweredCall(ActivityType::MissedWhatsApp, callAgainAt: now()->addDay());

        $this->assertSame('2027-01-10 15:00:00', $demo->fresh()->happened_at->toDateTimeString());
        $again = $lead->activities()->planned()->whereKeyNot($demo->id)->sole();
        $this->assertSame([ActivityType::WhatsApp, '2027-01-11 10:00:00'], [$again->type, $again->happened_at->toDateTimeString()]);
    }

    /** @return array<string, array{array<string, string|null>, string}> */
    public static function invalidCalls(): array
    {
        return [
            'another type of entry' => [['type' => 'payment'], 'type'],
            'a time that has not come yet' => [['happened_at' => '2027-01-10 11:00'], 'happened_at'],
            'calling again without a time' => [['date' => '2027-01-12'], 'time'],
            'calling again in the past' => [['date' => '2027-01-10', 'time' => '09:00'], 'time'],
        ];
    }

    /** @param  array<string, string|null>  $data */
    #[DataProvider('invalidCalls')]
    public function test_an_incorrect_entry_is_not_saved(array $data, string $field): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('noAnswer', data: $data)
            ->assertHasFormErrors([$field]);

        $this->assertSame(0, $lead->unansweredCalls()->count());
        $this->assertSame(LeadStage::New, $lead->fresh()->stage);
    }

    public function test_the_meeting_page_returns_to_the_lead_when_nobody_answers(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(CallLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('noAnswer', data: ['type' => 'missed_call'])
            ->assertHasNoFormErrors()
            ->assertRedirect(LeadResource::getUrl('view', ['record' => $lead]));

        $this->assertSame(1, $lead->unansweredCalls()->count());
    }

    public function test_someone_who_can_only_view_a_lead_cannot_record_a_call(): void
    {
        $lead = Lead::factory()->create();
        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->participants()->attach($viewer);

        $this->actingAs($viewer);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertActionHidden('noAnswer');
    }

    public function test_the_caller_can_delete_a_wrong_entry(): void
    {
        $call = Lead::factory()->create()->recordUnansweredCall(ActivityType::MissedCall);

        $this->assertTrue(auth()->user()->can('delete', $call));
    }
}
