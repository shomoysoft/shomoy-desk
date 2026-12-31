<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\QuestionStatus;
use App\Enums\ScheduleStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\CallLead;
use App\Filament\Resources\Questions\Pages\ManageQuestions;
use App\Filament\Resources\Questions\QuestionResource;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class CallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 10:00:00');
        $this->actingAs(User::factory()->withPermissions(['leads' => ['view', 'create', 'edit']])->create());
    }

    private function callPage(Lead $lead): Testable
    {
        return Livewire::test(CallLead::class, ['record' => $lead->getRouteKey()]);
    }

    public function test_the_question_bank_is_open_during_a_call(): void
    {
        $lead = Lead::factory()->create(['interest' => 'Mobile App']);
        $inactive = Question::factory()->create(['is_active' => false]);
        $own = LeadQuestion::factory()->create(['lead_id' => $lead->id]);

        $this->get(LeadResource::getUrl('call', ['record' => $lead]))->assertOk()
            ->assertSee(['Who makes the final decision?', $own->text, 'Mobile App', $lead->phone])
            ->assertDontSee($inactive->text);
    }

    public function test_an_answer_is_saved_at_once_and_belongs_to_the_call_afterwards(): void
    {
        $lead = Lead::factory()->create();
        $question = Question::factory()->create();
        $field = "data.answers.bank_{$question->id}";

        $call = $this->callPage($lead)->set($field, 'In KG')->assertSee('Saved');
        $asked = $lead->questions()->sole();
        $this->assertSame([$question->text, QuestionStatus::Answered, 'In KG'], [$asked->text, $asked->status, $asked->answers()->sole()->answer]);
        $this->assertSame(LeadStage::New, $lead->fresh()->stage);

        // Correcting it during the same call does not make a second answer.
        $call->set($field, 'In KG and sheets')->call('finish')->assertHasNoFormErrors()
            ->assertRedirect(LeadResource::getUrl('view', ['record' => $lead]));

        $conversation = $lead->communications()->sole();
        $answer = $asked->answers()->sole();
        $this->assertSame(['In KG and sheets', $conversation->id], [$answer->answer, $answer->activity_id]);
        $this->assertSame([ActivityType::Call, '1 question answered'], [$conversation->type, $conversation->description]);
        $this->assertSame(LeadStage::Contacted, $lead->fresh()->stage);
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertSee(['Questions and answers', 'In KG and sheets']);
    }

    public function test_a_later_call_shows_the_answer_and_keeps_it_when_it_changes(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $question->recordAnswer(QuestionStatus::Answered, 'In KG');
        $field = "data.answers.own_{$question->id}";

        $call = $this->callPage($lead)->assertSet($field, 'In KG')->set($field, '')->set($field, 'In KG');
        $this->assertSame(['In KG'], $question->answers()->pluck('answer')->all());

        $call->set($field, 'In tons');
        $this->assertSame(['In tons', 'In KG'], $question->answers()->pluck('answer')->all());

        // Emptying the box takes back only what was typed in this call.
        $call->set($field, '');
        $this->assertSame(['In KG'], $question->answers()->pluck('answer')->all());
        $this->assertSame(QuestionStatus::Answered, $question->refresh()->status);
    }

    public function test_a_call_closes_the_plan_for_today_and_sets_the_next_date(): void
    {
        $lead = Lead::factory()->create();
        $plan = $lead->planSchedule(ActivityType::Call, now()->addHour());

        $this->callPage($lead)->assertSet('data.plan_done', true)
            ->fillForm(['notes' => 'Wants a demo', 'method' => 'online_meeting', 'date' => '2027-01-12', 'time' => '15:30', 'agenda' => 'Demo'])
            ->call('finish')->assertHasNoFormErrors();

        // The notes are in the meeting that was scheduled, not in a second entry.
        $this->assertTrue($lead->communications()->held()->sole()->is($plan->refresh()));
        $this->assertSame(ScheduleStatus::Completed, $plan->schedule_status);
        $next = $lead->activities()->planned()->sole();
        $this->assertSame([ActivityType::OnlineMeeting, '2027-01-12 15:30:00', 'Demo'], [$next->type, $next->happened_at->toDateTimeString(), $next->agenda]);
        $this->assertSame('Wants a demo', $lead->communications()->held()->sole()->description);
    }

    public function test_a_call_records_who_was_on_the_phone_and_who_the_next_meeting_is_with(): void
    {
        $lead = Lead::factory()->create();
        $manager = $lead->contacts()->create(['name' => 'Karim Mia']);
        $plan = $lead->planSchedule(ActivityType::Call, now()->addHour(), contactIds: [$manager->id]);

        $this->callPage($lead)
            ->assertSet('data.talked_to', [$manager->id])
            ->fillForm(['notes' => 'Talked', 'method' => 'call', 'date' => '2027-01-12', 'time' => '15:30'])
            ->call('finish')->assertHasNoFormErrors();

        $this->assertSame([$manager->id], $plan->fresh()->contacts->modelKeys());
        $this->assertSame([$lead->primary_contact_id], $lead->activities()->planned()->sole()->contacts->modelKeys());
    }

    public function test_a_plan_for_another_day_stays_unless_the_user_says_it_is_done(): void
    {
        $lead = Lead::factory()->create();
        $plan = $lead->planSchedule(ActivityType::Call, now()->addWeek());

        $this->callPage($lead)->assertSet('data.plan_done', false)->fillForm(['notes' => 'No answer'])->call('finish')->assertHasNoFormErrors();

        $this->assertTrue($plan->refresh()->isPending());
    }

    public function test_a_call_needs_a_note_or_an_answer_and_a_complete_next_date(): void
    {
        $lead = Lead::factory()->create();

        $this->callPage($lead)->call('finish')->assertHasFormErrors(['notes' => 'required'])->assertHasNoFormErrors(['date', 'time']);
        $this->callPage($lead)->fillForm(['notes' => 'Talked', 'date' => '2027-01-12'])->call('finish')->assertHasFormErrors(['time' => 'required']);
        $this->callPage($lead)->fillForm(['notes' => 'Talked', 'date' => '2027-01-10', 'time' => '09:00'])->call('finish')->assertHasFormErrors(['time']);

        $this->assertSame(0, $lead->communications()->count());
    }

    public function test_only_people_who_can_edit_the_lead_can_open_a_call(): void
    {
        $lead = Lead::factory()->create();
        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->participants()->attach($viewer);
        $url = LeadResource::getUrl('call', ['record' => $lead]);

        $this->actingAs($viewer)->get($url)->assertForbidden();
        $this->actingAs(User::factory()->withPermissions(['leads' => ['view', 'edit']])->create())->get($url)->assertNotFound();
    }

    public function test_answers_are_shown_as_plain_text(): void
    {
        $lead = Lead::factory()->create();
        LeadQuestion::factory()->create(['lead_id' => $lead->id, 'text' => '<b>Unit</b>?'])->recordAnswer(QuestionStatus::Answered, '<i>KG</i>');

        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['<b>Unit</b>?', '<i>KG</i>'])->assertDontSeeHtml(['<b>Unit</b>', '<i>KG</i>']);
    }

    public function test_only_admins_manage_the_question_bank(): void
    {
        $this->get(QuestionResource::getUrl('index'))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get(QuestionResource::getUrl('index'))->assertOk()->assertSee('Who makes the final decision?');
        Livewire::test(ManageQuestions::class)
            ->callAction('create', data: ['text' => 'How do you count waste?', 'category' => 'production'])
            ->assertHasNoFormErrors();

        $question = Question::where('text', 'How do you count waste?')->sole();
        $admin = auth()->user();
        $this->assertTrue($admin->can('delete', $question));
        $this->callPage(Lead::factory()->create())->set("data.answers.bank_{$question->id}", 'By weight');
        $this->assertFalse($admin->can('delete', $question));
    }
}
