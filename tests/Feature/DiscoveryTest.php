<?php

namespace Tests\Feature;

use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\QuestionsRelationManager;
use App\Filament\Resources\Questions\Pages\ManageQuestions;
use App\Filament\Resources\Questions\QuestionResource;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\Question;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->withPermissions(['leads' => ['view', 'create', 'edit'], 'clients' => ['view']])->create();
        $this->actingAs($this->user);
    }

    private function questions(Lead $lead): Testable
    {
        return Livewire::test(QuestionsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);
    }

    public function test_only_admins_manage_the_question_bank(): void
    {
        $this->get(QuestionResource::getUrl('index'))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get(QuestionResource::getUrl('index'))->assertOk()->assertSee('Who makes the final decision?');
        Livewire::test(ManageQuestions::class)
            ->callAction('create', data: ['text' => 'How do you count waste?', 'category' => 'production', 'purpose' => 'For the stock formula'])
            ->assertHasNoFormErrors();

        $question = Question::where('text', 'How do you count waste?')->sole();
        $this->assertSame([QuestionCategory::Production, 'For the stock formula', true], [$question->category, $question->purpose, $question->is_active]);
    }

    public function test_a_question_that_was_used_can_only_be_made_inactive(): void
    {
        [$used, $unused] = Question::factory()->count(2)->create()->all();
        $lead = Lead::factory()->create();
        $lead->addQuestions([$used->id]);
        $admin = User::factory()->admin()->create();

        $this->assertFalse($admin->can('delete', $used));
        $this->assertTrue($admin->can('delete', $unused));

        $used->update(['is_active' => false]);
        $this->assertSame(0, Lead::factory()->create()->addQuestions([$used->id]));
        $this->assertSame(1, $lead->questions()->count());
    }

    public function test_questions_are_copied_from_the_bank_once_and_changed_for_the_lead_only(): void
    {
        $lead = Lead::factory()->create();
        [$first, $second] = Question::factory()->count(2)->create()->all();

        $this->questions($lead)
            ->callAction(TestAction::make('addFromBank')->table(), data: ['questions' => ['inventory' => [$first->id, $second->id]]])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated');
        $this->assertSame([$first->text, $second->text], $lead->questions()->pluck('text')->all());
        $this->assertSame(0, $lead->addQuestions([$first->id]));

        $copy = $lead->questions()->first();
        $this->questions($lead)
            ->callAction(TestAction::make('edit')->table($copy), data: ['text' => 'In which unit do you buy?'])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('create')->table(), data: ['text' => 'Do you sell offcuts?', 'category' => 'sales'])
            ->assertHasNoFormErrors();

        $this->assertNotSame('In which unit do you buy?', $first->refresh()->text);
        $this->assertSame(['In which unit do you buy?', $second->text, 'Do you sell offcuts?'], $lead->questions()->pluck('text')->all());
        $this->assertSame([1, 2, 3], $lead->questions()->pluck('position')->all());

        $this->questions($lead)->call('reorderTable', $lead->questions()->pluck('id')->reverse()->values()->all());
        $this->assertSame(['Do you sell offcuts?', $second->text, 'In which unit do you buy?'], $lead->questions()->pluck('text')->all());
    }

    public function test_every_answer_is_kept_with_the_clarification_it_replied_to(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $answer = fn (array $data) => $this->questions($lead)->callAction(TestAction::make('answer')->table($question->fresh()), data: $data);

        $answer(['status' => 'answered', 'answer' => ''])->assertHasFormErrors(['answer' => 'required']);
        $answer(['status' => 'needs_clarification', 'answer' => 'In KG'])->assertHasFormErrors(['clarification' => 'required']);
        $this->assertSame(0, $question->answers()->count());

        $answer(['status' => 'needs_clarification', 'answer' => 'In KG', 'clarification' => 'Also for sheets?'])->assertHasNoFormErrors();
        $this->assertSame([QuestionStatus::NeedsClarification, 'Also for sheets?'], [$question->refresh()->status, $question->clarification]);

        // Closing it needs the result.
        $answer(['status' => 'answered', 'answer' => ''])->assertHasFormErrors(['answer' => 'required']);
        $answer(['status' => 'answered', 'answer' => 'Sheets in square feet', 'notes' => 'Check with the manager'])->assertHasNoFormErrors();

        $this->assertSame([QuestionStatus::Answered, null], [$question->refresh()->status, $question->clarification]);
        $this->assertSame(
            [['Sheets in square feet', 'Also for sheets?', 'Check with the manager', $this->user->id], ['In KG', null, null, $this->user->id]],
            $question->answers()->get()->map(fn ($answer) => [$answer->answer, $answer->clarification, $answer->notes, $answer->user_id])->all(),
        );
        $this->questions($lead)->mountAction(TestAction::make('view')->table($question))
            ->assertMountedActionModalSee(['In KG', 'Sheets in square feet', 'Also for sheets?']);
    }

    public function test_an_answer_can_only_be_linked_to_an_interaction_of_the_same_lead(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $own = $lead->activities()->create(['type' => 'call', 'description' => 'Talked']);
        $other = Lead::factory()->create()->activities()->create(['type' => 'call', 'description' => 'Secret']);
        $answer = fn (int $activityId) => $this->questions($lead)
            ->callAction(TestAction::make('answer')->table($question), data: ['status' => 'answered', 'answer' => 'Yes', 'activity_id' => $activityId]);

        $answer($other->id)->assertHasFormErrors(['activity_id']);
        $answer($own->id)->assertHasNoFormErrors();
        $this->assertTrue($question->answers()->sole()->interaction->is($own));
    }

    public function test_save_and_next_walks_through_the_open_questions(): void
    {
        $lead = Lead::factory()->create();
        [$first, $done, $last] = LeadQuestion::factory()->count(3)->create(['lead_id' => $lead->id])->all();
        $done->recordAnswer(QuestionStatus::Answered, 'Known');

        $this->questions($lead)
            ->callAction(TestAction::make('askNext')->table())
            ->assertActionMounted(TestAction::make('answer')->table($first))
            ->fillForm(['status' => 'needs_clarification', 'answer' => 'Maybe', 'clarification' => 'Ask the owner'])
            ->callMountedAction(['next' => true])
            ->assertActionMounted(TestAction::make('answer')->table($last))
            ->assertSchemaStateSet(['status' => 'answered', 'answer' => null, 'clarification' => null])
            ->fillForm(['status' => 'not_applicable'])
            ->callMountedAction(['next' => true])
            // After the last question it returns to the one that is still open.
            ->assertActionMounted(TestAction::make('answer')->table($first))
            ->fillForm(['status' => 'answered', 'answer' => 'Yes'])
            ->callMountedAction(['next' => true])
            ->assertNotified('No more open questions in this list');

        $this->assertSame(['Yes', 'Maybe'], $first->answers()->pluck('answer')->all());
        $this->assertSame([QuestionStatus::NotApplicable, 0], [$last->refresh()->status, $last->answers()->count()]);
        $this->assertSame(1, $done->answers()->count());
    }

    public function test_questions_are_listed_by_status(): void
    {
        $lead = Lead::factory()->create();
        [$open, $answered] = LeadQuestion::factory()->count(2)->create(['lead_id' => $lead->id])->all();
        $answered->recordAnswer(QuestionStatus::Answered, 'Yes');

        $this->questions($lead)
            ->assertCanSeeTableRecords([$open, $answered], inOrder: true)
            ->set('activeTab', 'not_asked')->assertCanSeeTableRecords([$open])->assertCanNotSeeTableRecords([$answered])
            ->set('activeTab', 'answered')->assertCanSeeTableRecords([$answered])->assertCanNotSeeTableRecords([$open]);
    }

    public function test_questions_follow_the_permissions_on_their_lead(): void
    {
        $lead = Lead::factory()->create();
        [$unasked, $answered] = LeadQuestion::factory()->count(2)->create(['lead_id' => $lead->id])->all();
        $answered->recordAnswer(QuestionStatus::Answered, 'Yes');
        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $outsider = User::factory()->withPermissions(['leads' => ['view', 'edit', 'delete']])->create();

        $this->assertTrue($this->user->can('delete', $unasked));
        $this->assertFalse($this->user->can('delete', $answered));
        $this->assertFalse($outsider->can('view', $unasked));
        $this->assertFalse($outsider->can('update', $unasked));

        $lead->participants()->attach($viewer);
        $this->actingAs($viewer);
        $order = $lead->questions()->pluck('id')->all();
        $this->questions($lead)->assertCanSeeTableRecords([$unasked, $answered])
            ->assertActionHidden(TestAction::make('answer')->table($unasked))
            ->assertActionHidden(TestAction::make('addFromBank')->table())
            ->assertActionHidden(TestAction::make('create')->table())
            ->assertActionHidden(TestAction::make('askNext')->table())
            ->call('reorderTable', array_reverse($order));
        $this->assertSame($order, $lead->questions()->pluck('id')->all());
    }

    public function test_an_answer_becomes_a_requirement_that_remembers_its_question(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $foreign = LeadQuestion::factory()->create();
        $question->recordAnswer(QuestionStatus::Answered, 'In KG and square feet');
        $add = fn (array $data) => $this->questions($lead)
            ->callAction(TestAction::make('addRequirement')->table($question), data: ['title' => 'Two units', ...$data]);

        $add(['lead_question_id' => $foreign->id])->assertHasFormErrors(['lead_question_id']);
        $add([])->assertHasNoFormErrors();

        $requirement = $lead->requirements()->sole();
        $this->assertSame(['Two units', 'In KG and square feet'], [$requirement->title, $requirement->description]);
        $this->assertTrue($requirement->question->is($question));
    }

    public function test_the_summary_shows_confirmed_requirements_and_open_questions(): void
    {
        $lead = Lead::factory()->create();
        $lead->requirements()->create(['title' => 'Agreed feature', 'status' => 'confirmed']);
        $lead->requirements()->create(['title' => 'Refused feature', 'status' => 'rejected']);
        [$open, $answered] = LeadQuestion::factory()->count(2)->create(['lead_id' => $lead->id])->all();
        $open->recordAnswer(QuestionStatus::NeedsClarification, 'In KG', 'Also for sheets?');
        $answered->recordAnswer(QuestionStatus::Answered, 'Yes');

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction(TestAction::make('updateRequirements')->schemaComponent(), data: ['business_rules' => 'Waste is sold by KG', 'technical_notes' => 'Needs offline mode'])
            ->assertHasNoFormErrors()
            ->assertSchemaComponentStateSet('confirmed', ['Agreed feature'], 'infolist')
            ->assertSchemaComponentStateSet('still_to_ask', ["{$open->text} (Also for sheets?)"], 'infolist');

        $message = $lead->refresh()->whatsappSummary();
        $this->assertStringContainsString('Waste is sold by KG', $message);
        $this->assertStringNotContainsString('Needs offline mode', $message);
    }

    public function test_answers_stay_on_a_converted_lead_which_can_no_longer_be_deleted(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $lead = Lead::factory()->create();
        LeadQuestion::factory()->create(['lead_id' => $lead->id])->recordAnswer(QuestionStatus::Answered, 'In KG');
        $client = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS'])->client;

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionDisabled('delete');
        $url = LeadResource::getUrl('view', ['record' => $lead]);
        $this->get($url)->assertOk()->assertSee('In KG');
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->assertSee($url);
    }
}
