<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\QuestionStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Widgets\FollowUps;
use App\Models\DocumentRequest;
use App\Models\Lead;
use App\Models\LeadQuestion;
use App\Models\Requirement;
use App\Models\Task;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Tasks, requirements and checklists have no screens any more, but what was written there is kept. */
class EarlierRecordsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->admin()->create();
        $this->actingAs($this->user);
    }

    public function test_earlier_notes_requirements_and_answers_can_still_be_read(): void
    {
        $lead = Lead::factory()->create(['required_features' => 'Print invoices']);
        $lead->requirements()->create(['title' => '<b>Track</b> sheets', 'description' => 'After cutting', 'notes' => 'Ask the manager']);
        $question = LeadQuestion::factory()->create(['lead_id' => $lead->id, 'text' => 'In which unit?']);
        $question->recordAnswer(QuestionStatus::NeedsClarification, 'In KG', followUps: ['Also for sheets?']);

        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['Earlier notes', 'Print invoices', '<b>Track</b> sheets', 'After cutting', 'Ask the manager', 'In which unit?', 'In KG', 'Also for sheets?'])
            ->assertDontSeeHtml('<b>Track</b>')
            ->assertDontSee('Add requirement');

        $client = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS'])->client;
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()
            ->assertSee(['From the lead', '<b>Track</b> sheets', LeadResource::getUrl('view', ['record' => $lead])]);
    }

    public function test_everything_about_a_lead_can_be_copied_without_contact_details(): void
    {
        $this->travelTo('2027-01-10 10:00:00');
        $lead = Lead::factory()->create([
            'business_name' => 'Karim Traders', 'phone' => '01711111111', 'email' => 'karim@example.com', 'address' => 'Mirpur road',
            'problems' => "Stock is <b>wrong</b>\nNo reports", 'notes' => 'Prefers Bangla',
        ]);
        LeadQuestion::factory()->create(['lead_id' => $lead->id, 'text' => 'How many shops?']);
        LeadQuestion::factory()->create(['lead_id' => $lead->id, 'text' => 'In which unit?'])
            ->recordAnswer(QuestionStatus::NeedsClarification, 'In KG', followUps: ['Also for sheets?']);
        $lead->requirements()->create(['title' => 'Track sheets', 'description' => 'After cutting', 'notes' => 'Ask the manager']);
        Task::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'title' => 'Ask about stock', 'status' => 'completed', 'completion_notes' => 'They guess']);
        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Second talk']);
        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'First talk', 'happened_at' => now()->subDay()]);
        $lead->planSchedule(ActivityType::Call, now()->addDay(), 'Show the demo');

        $text = $lead->fresh()->plainText();

        $position = -1;
        foreach ([
            'Karim Traders', "Problems they are facing:\nStock is <b>wrong</b>\nNo reports", "General notes:\nPrefers Bangla",
            "How many shops?\nNot answered", "In which unit?\nIn KG\nAlso for sheets? Not answered",
            'Track sheets', "After cutting\nInternal notes: Ask the manager", 'Ask about stock', 'Result: They guess',
            'First talk', 'Second talk', 'Show the demo',
        ] as $part) {
            $this->assertStringContainsString($part, $text);
            $this->assertGreaterThan($position, $position = strpos($text, $part), "{$part} is not in its place");
        }
        foreach (['1711111111', 'karim@example.com', 'Mirpur road', 'Lead added from'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertActionVisible('copyEverything');
        $this->assertSame($lead->fresh()->businessName(), strtok($text, "\n"));
    }

    public function test_notes_of_closed_tasks_can_still_be_read(): void
    {
        $lead = Lead::factory()->create();
        $task = fn (array $data) => Task::factory()->create(['client_id' => null, 'lead_id' => $lead->id, ...$data]);
        $task(['title' => 'Ask about stock', 'description' => "<b>KG</b> or SFT?\nLeftovers?", 'status' => 'completed', 'completion_notes' => 'They guess']);
        $task(['title' => 'Visit the shop', 'status' => 'cancelled']);
        $task(['title' => 'Still open', 'status' => 'pending']);

        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['Earlier notes', 'Ask about stock', '<b>KG</b> or SFT?', 'Leftovers?', 'They guess', 'Visit the shop'])
            ->assertDontSee('Still open')
            ->assertDontSeeHtml('<b>KG</b>');
    }

    public function test_requirements_written_on_a_client_can_still_be_read(): void
    {
        $requirement = Requirement::factory()->create(['title' => 'Stock in KG and square feet']);

        $this->get(ClientResource::getUrl('view', ['record' => $requirement->client_id]))->assertOk()->assertSee('Stock in KG and square feet');
    }

    public function test_a_lead_with_answers_cannot_be_deleted(): void
    {
        $lead = Lead::factory()->create();
        LeadQuestion::factory()->create(['lead_id' => $lead->id]);

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionDisabled('delete');
    }

    public function test_editing_a_lead_or_its_older_interactions_loses_nothing(): void
    {
        $lead = Lead::factory()->create(['technical_notes' => 'Slow internet']);
        DocumentRequest::create(['lead_id' => $lead->id, 'name' => 'Cash memo']);
        $chat = $lead->recordInteraction(['type' => ActivityType::Messenger, 'description' => 'Talked', 'decisions' => 'They send the sheet'], [$lead->primary_contact_id]);

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->fillForm(['budget' => '50,000'])->call('save')->assertHasNoFormErrors();
        Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('edit')->table($chat), data: ['subject' => 'Stock'])
            ->assertHasNoFormErrors();

        $this->assertSame(['50,000', 'Slow internet', 1], [$lead->refresh()->budget, $lead->technical_notes, $lead->documentRequests()->count()]);
        $chat->refresh();
        $this->assertSame(['Stock', ActivityType::Messenger, 'They send the sheet', [$lead->primary_contact_id]], [$chat->subject, $chat->type, $chat->decisions, $chat->contacts->modelKeys()]);
    }

    public function test_the_removed_screens_are_gone(): void
    {
        $this->get('/tasks')->assertRedirect('/');
        $this->get('/activities')->assertRedirect('/');
        $this->get('/')->assertOk()->assertDontSee(['My tasks', 'Overdue']);
        Livewire::test(FollowUps::class)->assertSee('Upcoming meetings');
    }
}
