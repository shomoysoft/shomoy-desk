<?php

namespace Tests\Feature;

use App\Enums\Priority;
use App\Enums\QuestionCategory;
use App\Enums\QuestionStatus;
use App\Enums\RequirementStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\QuestionsRelationManager;
use App\Filament\Resources\Questions\Pages\ManageQuestions;
use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Shared\RequirementsRelationManager;
use App\Filament\Resources\Shared\TasksRelationManager;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\Question;
use App\Models\Requirement;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private function requirements(Lead $lead): Testable
    {
        return Livewire::test(RequirementsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);
    }

    private function tasks(Lead $lead): Testable
    {
        return Livewire::test(TasksRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);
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

    public function test_the_user_chooses_the_status_of_an_answer(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $answer = fn (array $data) => $this->questions($lead)->callAction(TestAction::make('answer')->table($question->fresh()), data: $data);

        $answer(['answer' => 'In KG'])->assertHasFormErrors(['status' => 'required']);
        $answer(['status' => 'answered', 'answer' => ''])->assertHasFormErrors(['answer' => 'required']);
        $this->assertSame([QuestionStatus::NotAsked, 0], [$question->refresh()->status, $question->answers()->count()]);

        $answer(['status' => 'answered', 'answer' => 'In KG'])->assertHasNoFormErrors();
        $this->assertSame(QuestionStatus::Answered, $question->refresh()->status);

        // A correction does not replace what was said first.
        $answer(['status' => 'answered', 'answer' => 'In tons', 'notes' => 'Check with the manager'])->assertHasNoFormErrors();
        $this->assertSame([['In tons', 'Check with the manager'], ['In KG', null]], $question->answers()->get()->map(fn ($answer) => [$answer->answer, $answer->notes])->all());
    }

    public function test_follow_up_questions_get_their_own_answers_and_leave_the_original_answer(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);
        $question->recordAnswer(QuestionStatus::Answered, 'We maintain everything manually');

        $this->questions($lead)
            ->callAction(TestAction::make('clarify')->table($question), data: ['follow_ups' => [['question' => 'By KG or by sheet?'], ['question' => 'Do you record leftovers?'], ['question' => '']]])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated')
            ->assertSee('2 follow-ups open');
        $this->assertSame(QuestionStatus::NeedsClarification, $question->refresh()->status);
        [$unit, $leftovers] = $question->followUps()->get()->all();
        $foreign = LeadQuestion::factory()->create();
        $foreign->requestClarification([['question' => 'Secret?']]);

        $this->questions($lead)
            ->callAction(TestAction::make('answer')->table($question), data: [
                'status' => 'needs_clarification', 'replies' => [$unit->id => 'By KG', $foreign->followUps()->sole()->id => 'Hacked'],
            ])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('markAnswered')->table($question))
            ->mountAction(TestAction::make('view')->table($question))
            ->assertMountedActionModalSee(['We maintain everything manually', 'By KG or by sheet?', 'By KG', 'Do you record leftovers?', 'Not answered yet']);

        $this->assertSame(QuestionStatus::Answered, $question->refresh()->status);
        $this->assertSame('We maintain everything manually', $question->answers()->sole()->answer);
        $this->assertSame(['By KG', null], [$unit->refresh()->answer, $leftovers->refresh()->answer]);
        $this->assertSame($this->user->id, $unit->user_id);
        $this->assertNull($foreign->followUps()->sole()->answer);
    }

    public function test_a_question_can_need_clarification_before_the_follow_up_is_written(): void
    {
        $lead = Lead::factory()->create();
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id]);

        $this->questions($lead)
            ->callAction(TestAction::make('clarify')->table($question))
            ->assertHasNoFormErrors()
            ->assertSee('Write down what we still need to ask.')
            // There is nothing yet to call answered.
            ->assertActionHidden(TestAction::make('markAnswered')->table($question));

        $this->assertSame([QuestionStatus::NeedsClarification, 0], [$question->refresh()->status, $question->followUps()->count()]);
    }

    public function test_only_follow_ups_without_an_answer_can_be_changed_or_removed(): void
    {
        $question = LeadQuestion::factory()->create();
        $question->requestClarification([['question' => 'Answered?'], ['question' => 'Typo?'], ['question' => 'Not needed?']]);
        [$answered, $typo, $unneeded] = $question->followUps()->get()->all();
        $question->recordAnswer(QuestionStatus::NeedsClarification, replies: [$answered->id => 'Yes']);
        // Added by a colleague after the form was opened.
        $question->requestClarification([['question' => 'From a colleague?']]);

        $question->requestClarification(
            [['id' => $answered->id, 'question' => 'Changed?'], ['id' => $typo->id, 'question' => 'Fixed?'], ['question' => 'New?']],
            [$answered->id, $typo->id, $unneeded->id],
        );

        $this->assertSame(['Answered?', 'Fixed?', 'From a colleague?', 'New?'], $question->followUps()->pluck('clarification')->all());
    }

    public function test_open_clarifications_from_before_become_follow_ups_once(): void
    {
        $question = LeadQuestion::factory()->create();
        $question->recordAnswer(QuestionStatus::NeedsClarification, 'In KG');
        DB::table('lead_questions')->where('id', $question->id)->update(['clarification' => 'Also for sheets?']);
        $migration = require glob(database_path('migrations/*_let_follow_up_questions_wait_for_an_answer.php'))[0];

        $migration->up();
        $migration->up();

        $this->assertSame([['Also for sheets?', null]], $question->followUps()->get()->map(fn ($followUp) => [$followUp->clarification, $followUp->answer])->all());
        $this->assertSame('In KG', $question->answers()->sole()->answer);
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
            ->fillForm(['status' => 'needs_clarification', 'answer' => 'Maybe', 'follow_ups' => [['question' => 'What does the owner say?']]])
            ->callMountedAction(['next' => true])
            ->assertActionMounted(TestAction::make('answer')->table($last))
            ->assertSchemaStateSet(['status' => null, 'answer' => null])
            ->fillForm(['status' => 'not_applicable'])
            ->callMountedAction(['next' => true])
            // After the last question it returns to the one that is still open.
            ->assertActionMounted(TestAction::make('answer')->table($first))
            ->fillForm(fn () => ['status' => 'answered', 'replies' => [$first->followUps()->sole()->id => 'Yes']])
            ->callMountedAction(['next' => true])
            ->assertNotified('No more open questions in this list');

        $this->assertSame(['Maybe', 'Yes'], [$first->answers()->sole()->answer, $first->followUps()->sole()->answer]);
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
            ->assertActionHidden(TestAction::make('clarify')->table($answered))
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

        $add(['title' => ''])->assertHasFormErrors(['title' => 'required']);
        // The question comes from the button, not from the form.
        $add(['lead_question_id' => $foreign->id])->assertHasNoFormErrors();

        $requirement = $lead->requirements()->sole();
        $this->assertSame(['Two units', 'In KG and square feet'], [$requirement->title, $requirement->description]);
        $this->assertTrue($requirement->question->is($question));
    }

    public function test_the_summary_groups_requirements_and_questions_by_status(): void
    {
        $lead = Lead::factory()->create(['business_rules' => 'Waste is sold by KG', 'technical_notes' => 'Slow internet']);
        foreach (['Agreed' => 'confirmed', 'Built' => 'done', 'Idea' => 'new', 'Unclear' => 'pending_clarification', 'Refused' => 'rejected'] as $title => $status) {
            $lead->requirements()->create(['title' => $title, 'status' => $status, 'category' => "{$title} category"]);
        }
        [$unasked, $unclear, $answered] = LeadQuestion::factory()->count(3)->create(['lead_id' => $lead->id])->all();
        $unclear->recordAnswer(QuestionStatus::NeedsClarification, 'In KG', followUps: ['Also for sheets?', 'Who weighs it?']);
        $answered->recordAnswer(QuestionStatus::Answered, 'Yes');
        $titles = fn (array $titles) => $lead->requirements()->whereIn('title', $titles)->oldest('id')->get()->all();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionDoesNotExist(TestAction::make('updateRequirements')->schemaComponent())
            ->assertSchemaComponentStateSet('confirmed', $titles(['Agreed', 'Built']), 'infolist')
            ->assertSchemaComponentStateSet('proposed', $titles(['Idea']), 'infolist')
            ->assertSchemaComponentStateSet('pending_clarification', $titles(['Unclear']), 'infolist')
            ->assertSchemaComponentStateSet('requirement_categories', ['Agreed category', 'Built category', 'Idea category', 'Unclear category'], 'infolist')
            ->assertSchemaComponentStateSet('summary_business_rules', 'Waste is sold by KG', 'infolist')
            ->assertSchemaComponentStateSet('to_clarify', ["{$unclear->text} (Also for sheets?; Who weighs it?)"], 'infolist')
            ->assertSchemaComponentStateSet('still_to_ask', [$unasked->text], 'infolist');

        $message = $lead->whatsappSummary();
        $this->assertStringContainsString('Waste is sold by KG', $message);
        $this->assertStringNotContainsString('Slow internet', $message);
    }

    public function test_the_summary_opens_the_requirement_and_follows_its_changes(): void
    {
        $lead = Lead::factory()->create();
        $requirement = $lead->requirements()->create(['title' => '<b>Track</b> sheets']);
        $foreign = Requirement::factory()->create();
        $page = Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertSeeHtml("{ requirement: {$requirement->id} }")
            ->assertDontSeeHtml('<b>Track</b>');

        $this->requirements($lead)
            ->dispatch('open-requirement', requirement: $requirement->id)
            ->assertActionMounted(TestAction::make('edit')->table($requirement))
            ->fillForm(['title' => 'Track leftovers', 'status' => 'confirmed'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated');
        $page->dispatch('profile-updated')
            ->assertSchemaComponentStateSet('confirmed', [$requirement->fresh()], 'infolist')
            ->assertSchemaComponentStateSet('proposed', null, 'infolist');

        $this->requirements($lead)->dispatch('open-requirement', requirement: $foreign->id)->assertActionNotMounted();

        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->participants()->attach($viewer);
        $this->actingAs($viewer);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertDontSeeHtml("{ requirement: {$requirement->id} }");
        $this->requirements($lead)->dispatch('open-requirement', requirement: $requirement->id)->assertActionNotMounted();
    }

    public function test_a_requirement_needs_only_a_title(): void
    {
        $lead = Lead::factory()->create();
        $create = TestAction::make('create')->table();

        $this->requirements($lead)
            ->mountAction($create)
            ->assertFormFieldExists('description')
            ->assertFormFieldDoesNotExist('category')
            ->assertFormFieldDoesNotExist('notes')
            ->fillForm(['title' => ''])->callMountedAction()->assertHasFormErrors(['title' => 'required'])
            ->fillForm(['title' => 'Track stock', 'status' => 'done'])->callMountedAction()->assertHasFormErrors(['status'])
            ->fillForm(['status' => 'new'])->callMountedAction()->assertHasNoFormErrors();

        $requirement = $lead->requirements()->sole();
        $this->assertSame(['Track stock', Priority::Medium, RequirementStatus::New], [$requirement->title, $requirement->priority, $requirement->status]);
        $this->requirements($lead)
            ->callAction(TestAction::make('edit')->table($requirement), data: ['category' => 'Inventory', 'status' => 'done'])
            ->assertHasNoFormErrors();
        $this->assertSame(['Inventory', RequirementStatus::Done], [$requirement->refresh()->category, $requirement->status]);
    }

    public function test_features_written_before_the_requirements_list_are_kept_as_earlier_notes(): void
    {
        $old = Lead::factory()->create(['required_features' => 'Print invoices']);

        Livewire::test(ViewLead::class, ['record' => $old->getRouteKey()])
            ->assertSee(['Earlier notes: features they asked for', 'Print invoices'])
            ->callAction(TestAction::make('updateBusiness')->schemaComponent(), data: ['business_rules' => 'Sells by KG'])
            ->assertHasNoFormErrors();
        $this->assertSame(['Print invoices', 'Sells by KG', 0], [$old->refresh()->required_features, $old->business_rules, $old->requirements()->count()]);

        Livewire::test(EditLead::class, ['record' => $old->getRouteKey()])->assertFormFieldVisible('required_features')
            ->fillForm(['required_features' => 'Print receipts'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Print receipts', $old->refresh()->required_features);

        $new = Lead::factory()->create();
        Livewire::test(EditLead::class, ['record' => $new->getRouteKey()])->assertFormFieldHidden('required_features');
        Livewire::test(ViewLead::class, ['record' => $new->getRouteKey()])->assertDontSee('Earlier notes');
    }

    public function test_discovery_of_yen_laser_cutting_from_question_to_summary(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Yen Laser Cutting']);
        $template = Question::factory()->create(['text' => 'How do you currently manage your inventory?']);
        $lead->addQuestions([$template->id]);
        $question = $lead->questions()->sole();

        $this->questions($lead)
            ->callAction(TestAction::make('answer')->table($question), data: ['status' => 'needs_clarification', 'answer' => 'We maintain everything manually.', 'follow_ups' => [['question' => 'Do you record leftover material after cutting?']]])
            ->assertHasNoFormErrors();
        $followUp = $question->followUps()->sole();
        $this->questions($lead)
            ->callAction(TestAction::make('answer')->table($question), data: ['status' => 'answered', 'replies' => [$followUp->id => 'No, we guess.']])
            ->assertHasNoFormErrors();
        $this->requirements($lead)
            ->callAction(TestAction::make('create')->table(), data: ['title' => 'Track remaining sheet material after cutting'])
            ->assertHasNoFormErrors();
        $this->tasks($lead)
            ->callAction(TestAction::make('create')->table(), data: ['title' => 'Collect a sample inventory spreadsheet'])
            ->assertHasNoFormErrors();

        $this->assertSame(['We maintain everything manually.', 'No, we guess.'], [$question->answers()->sole()->answer, $followUp->refresh()->answer]);
        $this->assertSame(['Track remaining sheet material after cutting'], $lead->requirements()->pluck('title')->all());
        $this->assertSame(['Collect a sample inventory spreadsheet'], $lead->tasks()->pluck('title')->all());
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertSchemaComponentStateSet('proposed', [$lead->requirements()->sole()], 'infolist')
            ->assertSchemaComponentStateSet('to_clarify', null, 'infolist');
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
