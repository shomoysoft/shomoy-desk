<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\ProjectStatus;
use App\Filament\Pages\CallGuide;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\DocumentRequestsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Widgets\CallToday;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class LeadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);
        $this->actingAs(User::factory()->create());
    }

    public function test_lead_pages_render(): void
    {
        $lead = Lead::factory()->withRequirements()->create(['problems' => '<b>Dues</b>']);
        $lead->requestDocuments(['Cash memo']);

        $this->get(LeadResource::getUrl('index'))->assertOk();
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee('Stock, sales and due tracking')
            ->assertSee('<b>Dues</b>');
        $this->get(LeadResource::getUrl('edit', ['record' => $lead]))->assertOk();
        $this->get(CallGuide::getUrl())->assertOk()
            ->assertSee('Never end a call without a next follow-up date')
            ->assertSee('Who makes the final decision?');

        foreach ([DocumentRequestsRelationManager::class, FilesRelationManager::class, ActivitiesRelationManager::class] as $manager) {
            Livewire::test($manager, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])->assertOk();
        }
    }

    public function test_quick_add_creates_a_new_lead_due_today(): void
    {
        Livewire::test(ListLeads::class)
            ->callAction('create', data: ['name' => 'Karim', 'phone' => '01711111111'])
            ->assertHasNoFormErrors();

        $lead = Lead::sole();
        $this->assertSame(LeadStage::New, $lead->stage);
        $this->assertTrue($lead->next_follow_up_date->isToday());
    }

    public function test_logging_a_call_saves_answers_checklist_timeline_and_follow_up(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('logCall', data: [
                'business_name' => 'Karim Traders',
                'problems' => 'Dues are forgotten',
                'request_documents' => ['Cash memo', 'Monthly report'],
                'next_follow_up_date' => today()->addDays(3)->toDateString(),
                'summary' => 'Wants stock software',
            ])
            ->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame('Karim Traders', $lead->business_name);
        $this->assertSame(LeadStage::RequirementsCollected, $lead->stage);
        $this->assertTrue($lead->next_follow_up_date->isSameDay(today()->addDays(3)));
        $this->assertSame(['Cash memo', 'Monthly report'], $lead->documentRequests()->pending()->pluck('name')->all());
        $this->assertStringContainsString('Wants stock software', $lead->activities()->where('type', ActivityType::Call)->sole()->description);
    }

    public function test_a_call_cannot_be_saved_without_a_follow_up_date(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('logCall', data: ['summary' => 'Will think about it'])
            ->assertHasFormErrors(['next_follow_up_date' => 'required']);

        $this->assertSame(LeadStage::New, $lead->refresh()->stage);
    }

    public function test_an_uninterested_lead_is_closed_and_a_later_call_reopens_it(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('logCall', data: ['is_lost' => true, 'lost_reason' => 'Budget too low'])
            ->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame(LeadStage::Lost, $lead->stage);
        $this->assertSame('Budget too low', $lead->lost_reason);
        $this->assertNull($lead->next_follow_up_date);

        $lead->logContact(ActivityType::Call, nextFollowUp: today()->addWeek());

        $this->assertSame(LeadStage::Contacted, $lead->refresh()->stage);
        $this->assertNull($lead->lost_reason);
    }

    public function test_call_today_lists_only_open_leads_that_are_due(): void
    {
        $today = Lead::factory()->create();
        $missed = Lead::factory()->create(['next_follow_up_date' => today()->subDays(2)]);
        $later = Lead::factory()->create(['next_follow_up_date' => today()->addDay()]);
        $lost = Lead::factory()->create(['stage' => LeadStage::Lost]);

        Livewire::test(CallToday::class)
            ->assertCanSeeTableRecords([$missed, $today], inOrder: true)
            ->assertCanNotSeeTableRecords([$later, $lost]);

        Livewire::test(ListLeads::class)
            ->set('activeTab', 'today')
            ->assertCanSeeTableRecords([$missed, $today])
            ->assertCanNotSeeTableRecords([$later, $lost]);
    }

    public function test_several_photos_upload_at_once_and_complete_the_checklist(): void
    {
        $lead = Lead::factory()->withRequirements()->create();
        $lead->requestDocuments(['Cash memo']);
        $request = $lead->documentRequests()->sole();

        Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('uploadFiles')->table(), data: [
                'document_request_id' => $request->id,
                'files' => [UploadedFile::fake()->image('memo-1.jpg'), UploadedFile::fake()->image('memo-2.jpg')],
            ])
            ->assertHasNoFormErrors();

        $documents = $lead->documents()->get();
        $this->assertEqualsCanonicalizing(['memo-1.jpg', 'memo-2.jpg'], $documents->pluck('file_name')->all());
        $documents->each(fn (Document $document) => Storage::disk(Document::DISK)->assertExists($document->file_path));
        $this->assertNotNull($request->refresh()->received_at);
        $this->assertSame(LeadStage::DocumentsReceived, $lead->refresh()->stage);
        $this->assertSame(1, $lead->activities()->where('type', ActivityType::Document)->count());
    }

    public function test_html_files_are_rejected(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('uploadFiles', data: ['files' => [UploadedFile::fake()->createWithContent('page.html', '<html><script>1</script></html>')]])
            ->assertHasFormErrors();

        $this->assertSame(0, Document::count());
    }

    public function test_converting_hands_everything_to_a_new_client_and_project(): void
    {
        $lead = Lead::factory()->withRequirements()->create(['business_name' => 'Karim Traders']);
        Storage::disk(Document::DISK)->put('leads/1/memo.jpg', 'x');
        $lead->attachFiles(['leads/1/memo.jpg' => 'memo.jpg']);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('convert', data: ['project_name' => 'Stock software', 'total_value' => 60000])
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $project = Project::sole();
        $this->assertSame('Karim Traders', $project->client->company_name);
        $this->assertSame($lead->phone, $project->client->phone);
        $this->assertStringContainsString('Stock, sales and due tracking', $project->description);
        $this->assertSame(1, $project->documents()->count());
        $this->assertTrue($project->activities()->where('description', 'like', 'Lead added%')->exists());
        $this->assertTrue($lead->refresh()->isConverted());

        $this->get(ProposalResource::getUrl('create', ['project_id' => $project->id]))
            ->assertOk()
            ->assertSee('Stock, sales and due tracking');
    }

    public function test_converting_twice_or_into_an_existing_client_creates_no_duplicates(): void
    {
        $client = Client::factory()->create();
        $lead = Lead::factory()->create();
        $stale = Lead::find($lead->id);

        $first = LeadConverter::convert($lead, ['client_id' => $client->id, 'project_name' => 'POS']);
        $second = LeadConverter::convert($stale, ['client_id' => $client->id, 'project_name' => 'POS']);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, Client::count());
        $this->assertSame(1, Project::count());
    }

    public function test_converted_lead_follows_its_project_status(): void
    {
        $lead = Lead::factory()->create();
        $project = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS']);

        $project->update(['status' => ProjectStatus::ProposalSent]);
        $this->assertSame(LeadStage::ProposalSent, $lead->refresh()->stage);

        $project->update(['status' => ProjectStatus::Approved]);
        $this->assertSame(LeadStage::Won, $lead->refresh()->stage);
    }

    public function test_whatsapp_summary_uses_international_number_and_hides_internal_answers(): void
    {
        $lead = Lead::factory()->withRequirements()->create(['phone' => '01711-222333', 'budget' => 'SECRET-BUDGET']);
        $lead->requestDocuments(['Cash memo']);

        $this->assertStringStartsWith('https://wa.me/8801711222333?text=', $lead->whatsappUrl($lead->whatsappSummary()));
        $this->assertStringContainsString('- Cash memo', $lead->whatsappSummary());
        $this->assertStringNotContainsString('SECRET-BUDGET', $lead->whatsappSummary());
    }

    public function test_deleting_a_lead_removes_its_files_but_keeps_those_of_a_client(): void
    {
        $disk = Storage::disk(Document::DISK);
        $disk->put('leads/a.jpg', 'x');
        $disk->put('leads/b.jpg', 'x');
        $dropped = Lead::factory()->create();
        $dropped->attachFiles(['leads/a.jpg' => 'a.jpg']);
        $converted = Lead::factory()->create();
        $converted->attachFiles(['leads/b.jpg' => 'b.jpg']);
        LeadConverter::convert($converted, ['company_name' => 'Karim Traders', 'project_name' => 'POS']);

        $dropped->delete();
        $converted->delete();

        $disk->assertMissing('leads/a.jpg');
        $disk->assertExists('leads/b.jpg');
        $this->assertSame('b.jpg', Document::sole()->file_name);
        $this->assertTrue(Activity::where('description', 'like', 'Lead converted%')->exists());
    }

    public function test_only_admins_can_delete_leads(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionHidden('delete');

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionVisible('delete');
    }
}
