<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\LeadStage;
use App\Enums\PermissionSection;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Filament\Pages\CallGuide;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Widgets\FollowUps;
use App\Filament\Widgets\LeadStats;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

        $everythingButDelete = collect(PermissionSection::cases())
            ->mapWithKeys(fn (PermissionSection $section) => [$section->value => ['view', 'create', 'edit']])
            ->all();
        $this->actingAs(User::factory()->withPermissions($everythingButDelete)->create());
    }

    public function test_lead_pages_render(): void
    {
        $lead = Lead::factory()->withRequirements()->create(['problems' => '<b>Dues</b>']);
        $lead->requestDocuments(['Cash memo']);
        $lead->logContact(ActivityType::Messenger, "<i>First</i>\nline", today()->addDay(), 'Too costly', 'Send demo');

        $this->get(LeadResource::getUrl('index'))->assertOk();
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['Overview', 'Contacts', 'Conversation', 'Tasks', 'Discovery', 'Requirements', 'Documents', 'Proposals', 'Send demo'])
            ->assertSee('Stock, sales and due tracking')
            ->assertSee('<b>Dues</b>')
            ->assertSee('<i>First</i>')
            ->assertSee('Too costly')
            ->assertSee('Documents to ask for')
            ->assertSee('Convert the lead to a client first');
        $this->get(LeadResource::getUrl('edit', ['record' => $lead]))->assertOk();
        $this->get(CallGuide::getUrl())->assertOk()
            ->assertSee('Never end a call without a next follow-up date');
    }

    public function test_quick_add_creates_a_new_lead_due_today(): void
    {
        Livewire::test(ListLeads::class)
            ->callAction('create', data: ['name' => 'Karim', 'phone' => '01711111111'])
            ->assertHasNoFormErrors();

        $lead = Lead::sole();
        $this->assertSame(LeadStage::New, $lead->stage);
        $task = $lead->tasks()->sole();
        $this->assertSame(['Follow up', auth()->id()], [$task->title, $task->assigned_to]);
        $this->assertTrue($task->due_at->isToday());
    }

    public function test_the_profile_can_be_edited(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm(['whatsapp' => '01822222222', 'address' => 'Mirpur, Dhaka'])
            ->call('save')
            ->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame('Mirpur, Dhaka', $lead->address);
        $this->assertTrue($lead->assignee->is(auth()->user()));
        $this->assertSame('https://wa.me/8801822222222', $lead->whatsappUrl());
    }

    public function test_adding_a_communication_saves_the_record_follow_up_and_status(): void
    {
        $lead = Lead::factory()->create();
        $happenedAt = now()->subHour()->startOfMinute();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('addInteraction', data: [
                'type' => 'online_meeting',
                'happened_at' => $happenedAt->toDateTimeString(),
                'description' => 'Showed the demo',
                'client_notes' => 'Wants Bangla screens',
                'next_action' => 'Send price',
                'follow_up_date' => today()->addDays(3)->toDateString(),
                'stage' => LeadStage::Interested->value,
            ])
            ->assertHasNoFormErrors();

        $record = $lead->communications()->sole();
        $this->assertSame(ActivityType::OnlineMeeting, $record->type);
        $this->assertSame(['Showed the demo', 'Wants Bangla screens', 'Send price'], [$record->description, $record->client_notes, $record->next_action]);
        $this->assertTrue($record->happened_at->equalTo($happenedAt));
        $this->assertTrue($record->follow_up_date->isSameDay(today()->addDays(3)));

        $lead->refresh();
        $this->assertSame(LeadStage::Interested, $lead->stage);
        $task = $lead->tasks()->sole();
        $this->assertSame(['Send price', auth()->id()], [$task->title, $task->assigned_to]);
        $this->assertTrue($task->interaction->is($record));
        $this->assertTrue($task->due_at->isSameDay(today()->addDays(3)));
    }

    public function test_a_lead_without_a_next_task_is_listed_so_it_is_not_forgotten(): void
    {
        $lead = Lead::factory()->create();
        $planned = Lead::factory()->withFollowUp(today()->addDay())->create();
        $lost = Lead::factory()->create(['stage' => LeadStage::Lost]);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Will think about it'])
            ->assertHasNoFormErrors();

        $this->assertSame(1, $lead->communications()->count());
        $this->assertSame(0, $lead->tasks()->count());
        Livewire::test(ListLeads::class)
            ->set('activeTab', 'unplanned')
            ->assertCanSeeTableRecords([$lead])
            ->assertCanNotSeeTableRecords([$planned, $lost]);
    }

    public function test_a_lost_lead_is_closed_and_talking_again_reopens_it(): void
    {
        $lead = Lead::factory()->withFollowUp(today()->addDay())->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Said no', 'stage' => LeadStage::Lost->value, 'lost_reason' => 'Budget too low', 'cancel_tasks' => true])
            ->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame(LeadStage::Lost, $lead->stage);
        $this->assertSame('Budget too low', $lead->lost_reason);
        $this->assertSame(TaskStatus::Cancelled, $lead->tasks()->sole()->status);

        $lead->logContact(ActivityType::Call, 'Called back', today()->addWeek());

        $this->assertSame(LeadStage::Contacted, $lead->refresh()->stage);
        $this->assertNull($lead->lost_reason);
        $this->assertTrue($lead->nextTask->due_at->isSameDay(today()->addWeek()));
    }

    public function test_a_lead_that_did_not_respond_stays_open_until_we_talk_to_them(): void
    {
        $lead = Lead::factory()->create();
        $add = fn (array $data) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('addInteraction', data: $data)->assertHasNoFormErrors();

        $add(['description' => 'Rang twice', 'stage' => LeadStage::NoResponse->value]);
        $this->assertSame(LeadStage::NoResponse, $lead->refresh()->stage);
        Livewire::test(ListLeads::class)->assertCanSeeTableRecords([$lead]);

        $add(['description' => 'Called back']);
        $this->assertSame(LeadStage::Contacted, $lead->refresh()->stage);
    }

    public function test_the_list_shows_the_service_status_and_notes_of_each_lead(): void
    {
        $noted = Lead::factory()->create(['interest' => 'Mobile App', 'notes' => 'Prefers evening calls']);
        $noted->logContact(ActivityType::Call, 'Older call', at: now()->subDays(3));
        $noted->logContact(ActivityType::Call, 'Asked for a demo', at: now()->subDay());
        $noted->planMeeting(ActivityType::Meeting, 'Demo', now()->addDay());
        $called = Lead::factory()->create(['notes' => null]);
        $called->logContact(ActivityType::Call, 'Phone was off', stage: LeadStage::NoResponse);
        $new = Lead::factory()->create(['notes' => null]);
        $day = now()->subDay()->format('d M');

        Livewire::test(ListLeads::class)
            ->assertCanRenderTableColumn('interest')
            ->assertSee(['Mobile App', 'Not Contacted', 'Did Not Respond', 'No notes'])
            ->assertTableColumnStateSet('client_notes', 'Prefers evening calls', $noted)
            ->assertTableColumnHasDescription('client_notes', "{$day}, Phone Call: Asked for a demo", $noted)
            ->assertTableColumnStateSet('client_notes', now()->format('d M').', Phone Call: Phone was off', $called)
            ->assertTableColumnStateSet('client_notes', null, $new);
    }

    public function test_an_interaction_finishes_the_chosen_tasks_only(): void
    {
        $lead = Lead::factory()->create();
        $done = $lead->planFollowUp(today(), 'Send the demo');
        $open = $lead->planFollowUp(today()->addWeek(), 'Visit the shop');
        $other = Lead::factory()->create()->planFollowUp(today());
        $add = fn (array $taskIds) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Liked the demo', 'completed_task_ids' => $taskIds]);

        $add([$done->id])->assertHasNoFormErrors();
        $this->assertSame([TaskStatus::Completed, TaskStatus::Pending], [$done->refresh()->status, $open->refresh()->status]);
        $this->assertTrue($lead->nextTask->is($open));

        $add([$other->id])->assertHasFormErrors();
        $this->assertSame(TaskStatus::Pending, $other->refresh()->status);
    }

    public function test_communications_hide_system_entries_until_asked(): void
    {
        $lead = Lead::factory()->create();
        $lead->logContact(ActivityType::Call, 'Talked', today()->addDay());
        $call = $lead->communications()->sole();
        $system = $lead->activities()->where('type', ActivityType::System)->sole();

        Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->assertCanSeeTableRecords([$call])
            ->assertCanNotSeeTableRecords([$system])
            ->filterTable('show', 'all')
            ->assertCanSeeTableRecords([$call, $system]);
    }

    public function test_writing_requirements_leaves_the_status_to_the_user(): void
    {
        $lead = Lead::factory()->create(['stage' => LeadStage::Interested]);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction(TestAction::make('updateBusiness')->schemaComponent(), data: ['problems' => 'Dues are forgotten', 'budget' => '50,000'])
            ->assertHasNoFormErrors();

        $this->assertSame('Dues are forgotten', $lead->refresh()->problems);
        $this->assertSame(LeadStage::Interested, $lead->stage);
    }

    public function test_follow_up_later_needs_a_date_and_moves_the_next_task(): void
    {
        $lead = Lead::factory()->create();
        $change = fn (?string $date) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('changeStatus', data: ['stage' => LeadStage::FollowUpLater->value, 'follow_up_date' => $date]);

        $change(null)->assertHasFormErrors(['follow_up_date' => 'required']);

        $change(today()->addMonth()->toDateString())->assertHasNoFormErrors();
        $this->assertSame(LeadStage::FollowUpLater, $lead->refresh()->stage);
        $this->assertTrue($lead->nextTask->due_at->isSameDay(today()->addMonth()));

        // A second change moves the same task instead of adding another one.
        $change(today()->addDays(10)->toDateString())->assertHasNoFormErrors();
        $this->assertTrue($lead->tasks()->sole()->due_at->isSameDay(today()->addDays(10)));
    }

    public function test_follow_up_lists_show_open_leads_by_their_next_task(): void
    {
        $soon = Lead::factory()->withFollowUp(today()->addDay())->create();
        $today = Lead::factory()->withFollowUp(today())->create();
        // Only the earliest open task counts.
        $missed = Lead::factory()->withFollowUp(today()->addMonth())->withFollowUp(today()->subDays(2))->create();
        $later = Lead::factory()->withFollowUp(today()->addMonth())->create();
        $later->planFollowUp(today()->subWeek())->update(['status' => TaskStatus::Completed]);
        $lost = Lead::factory()->withFollowUp(today())->create(['stage' => LeadStage::Lost]);

        Livewire::test(FollowUps::class)
            ->assertCanSeeTableRecords([$missed, $today, $soon], inOrder: true)
            ->assertCanNotSeeTableRecords([$later, $lost]);

        Livewire::test(ListLeads::class)
            ->assertCanSeeTableRecords([$missed, $today, $soon, $later], inOrder: true)
            ->set('activeTab', 'today')
            ->assertCanSeeTableRecords([$missed, $today])
            ->assertCanNotSeeTableRecords([$soon, $later, $lost])
            ->filterTable('overdue')
            ->assertCanSeeTableRecords([$missed])
            ->assertCanNotSeeTableRecords([$today])
            ->resetTableFilters()
            ->set('activeTab', 'upcoming')
            ->assertCanSeeTableRecords([$soon, $later])
            ->assertCanNotSeeTableRecords([$missed, $today, $lost]);
    }

    public function test_dashboard_counts_leads_and_links_to_the_filtered_list(): void
    {
        $interested = Lead::factory()->count(2)->withFollowUp(today()->addDay())->create(['stage' => LeadStage::Interested]);
        $new = Lead::factory()->withFollowUp(today())->create();

        Livewire::test(LeadStats::class)
            ->assertSeeInOrder(['Total leads', '3', 'New leads', '1', 'Interested', '2', 'Upcoming follow-ups', '2', '1 due today or overdue']);

        Livewire::withQueryParams(['tab' => 'all', 'filters' => ['stage' => ['values' => ['interested']]]])
            ->test(ListLeads::class)
            ->assertCanSeeTableRecords($interested)
            ->assertCanNotSeeTableRecords([$new]);
    }

    public function test_several_documents_upload_at_once_with_details(): void
    {
        $lead = Lead::factory()->create();
        $lead->requestDocuments(['Cash memo']);
        $request = $lead->documentRequests()->sole();

        Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('uploadFiles')->table(), data: [
                'files' => [UploadedFile::fake()->image('memo-1.jpg'), UploadedFile::fake()->image('memo-2.jpg')],
                'category' => DocumentCategory::CashMemo->value,
                'title' => 'June memo',
                'description' => 'From the Mirpur shop',
                'document_request_id' => $request->id,
            ])
            ->assertHasNoFormErrors();

        $documents = $lead->documents()->get();
        $this->assertEqualsCanonicalizing(['memo-1.jpg', 'memo-2.jpg'], $documents->pluck('file_name')->all());
        $this->assertEqualsCanonicalizing(['June memo (1)', 'June memo (2)'], $documents->pluck('title')->all());
        $this->assertSame(['From the Mirpur shop'], $documents->pluck('description')->unique()->all());
        $this->assertSame(DocumentCategory::CashMemo, $documents[0]->category);
        $documents->each(fn (Document $document) => Storage::disk(Document::DISK)->assertExists($document->file_path));
        $this->assertNotNull($request->refresh()->received_at);
        $this->assertSame(1, $lead->activities()->where('type', ActivityType::Document)->count());

        Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('edit')->table($documents[0]), data: ['title' => 'Renamed'])
            ->assertHasNoFormErrors();
        $this->assertSame('Renamed', $documents[0]->refresh()->title);
    }

    public function test_html_files_are_rejected(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('uploadFiles', data: [
                'files' => [UploadedFile::fake()->createWithContent('page.html', '<html><script>1</script></html>')],
                'category' => DocumentCategory::Other->value,
            ])
            ->assertHasFormErrors();

        $this->assertSame(0, Document::count());
    }

    public function test_guests_cannot_open_lead_documents(): void
    {
        Storage::disk(Document::DISK)->put('leads/memo.jpg', 'x');
        $lead = Lead::factory()->create();
        $lead->attachFiles(['leads/memo.jpg' => 'memo.jpg']);
        $document = $lead->documents()->sole();

        $this->get($document->viewUrl())->assertOk();

        auth()->logout();
        $this->get($document->viewUrl())->assertRedirect();
        $this->get($document->downloadUrl())->assertRedirect();
    }

    public function test_converting_hands_everything_to_a_new_client_and_project(): void
    {
        $lead = Lead::factory()->withRequirements()->create(['business_name' => 'Karim Traders']);
        $lead->logContact(ActivityType::Call, 'Agreed on the price', today()->addDay(), 'Wants it before Eid');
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
        $this->assertTrue($lead->refresh()->isConverted());

        Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
            ->assertSee('Agreed on the price')
            ->assertSee('Wants it before Eid');

        $this->get(ProposalResource::getUrl('create', ['project_id' => $project->id]))
            ->assertOk()
            ->assertSee('Stock, sales and due tracking');
    }

    public function test_the_proposals_tab_converts_first_and_then_lists_only_this_leads_proposals(): void
    {
        $lead = Lead::factory()->create();
        $manager = fn () => Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);

        $manager()
            ->assertActionHidden(TestAction::make('create')->table())
            ->callAction(TestAction::make('convert')->table(), data: ['company_name' => 'Karim Traders', 'project_name' => 'POS'])
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $make = fn (Project $project) => Proposal::create(['project_id' => $project->id, 'title' => 'POS', 'issue_date' => today(), 'items' => []]);
        $own = $make($lead->fresh()->project);
        $other = $make(Project::factory()->create());

        $manager()
            ->assertActionVisible(TestAction::make('create')->table())
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_the_proposals_tab_says_what_to_do_when_a_lead_is_lost(): void
    {
        $lead = Lead::factory()->create(['stage' => LeadStage::Lost]);

        Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->assertActionHidden(TestAction::make('convert')->table())
            ->assertSee('This lead is marked as lost');
    }

    public function test_the_convert_form_asks_for_a_client_only_when_the_business_is_already_one(): void
    {
        $client = Client::factory()->create(['phone' => '01711222333']);
        $repeat = Lead::factory()->create(['phone' => '01711222333']);
        $new = Lead::factory()->create(['phone' => '01999999999']);
        $convert = fn (Lead $lead) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->mountAction('convert');

        $convert($new)
            ->assertFormFieldHidden('client_id')
            ->assertFormFieldVisible('company_name')
            ->fillForm(['is_existing_client' => true])
            ->assertFormFieldVisible('client_id')
            ->assertFormFieldHidden('company_name')
            ->callMountedAction()
            ->assertHasFormErrors(['client_id' => 'required']);

        $convert($repeat)
            ->assertSchemaStateSet(['is_existing_client' => true, 'client_id' => $client->id])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertTrue($repeat->refresh()->client->is($client));
        $this->assertSame(1, Client::count());
    }

    public function test_an_existing_client_is_found_by_phone_whatsapp_or_email(): void
    {
        $byPhone = Client::factory()->create(['phone' => '+880 1711-222333', 'email' => null]);
        $byEmail = Client::factory()->create(['phone' => null, 'email' => 'Info@Karim.example']);

        $this->assertTrue(LeadConverter::matchingClient(Lead::factory()->create(['phone' => '01711222333']))->is($byPhone));
        $this->assertTrue(LeadConverter::matchingClient(Lead::factory()->create(['phone' => '01999999999', 'whatsapp' => '01711 222333']))->is($byPhone));
        $this->assertTrue(LeadConverter::matchingClient(Lead::factory()->create(['phone' => '01999999999', 'email' => 'info@karim.example']))->is($byEmail));
        $this->assertNull(LeadConverter::matchingClient(Lead::factory()->create(['phone' => '01999999999'])));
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
        $lead = Lead::factory()->withRequirements()->create([
            'phone' => '01711-222333', 'budget' => 'SECRET-BUDGET', 'observations' => 'SECRET-NOTE',
        ]);
        $lead->requestDocuments(['Cash memo']);

        $this->assertStringStartsWith('https://wa.me/8801711222333?text=', $lead->whatsappUrl($lead->whatsappSummary()));
        $this->assertStringContainsString('- Cash memo', $lead->whatsappSummary());
        $this->assertStringNotContainsString('SECRET', $lead->whatsappSummary());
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

    public function test_deleting_leads_needs_the_delete_permission(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionHidden('delete');

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertActionVisible('delete');
    }

    public function test_a_lead_needs_one_way_to_be_reached(): void
    {
        $add = fn (array $data) => Livewire::test(ListLeads::class)->callAction('create', data: ['name' => 'Karim', ...$data]);

        $add([])->assertHasFormErrors(['phone' => 'required_without_all']);
        $add(['messenger_url' => 'javascript:alert(1)'])->assertHasFormErrors(['messenger_url']);
        $add(['messenger_url' => 'https://m.me/karim'])->assertHasNoFormErrors();

        $lead = Lead::sole();
        $this->assertNull($lead->whatsappUrl());
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionVisible('messengerChat')
            ->assertActionHidden('whatsappSummary');

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm(['business_name' => 'Karim Traders'])->call('save')->assertHasNoFormErrors();

        $client = LeadConverter::convert($lead->refresh(), ['company_name' => 'Karim Traders', 'project_name' => 'POS'])->client;
        $this->assertSame([null, 'Messenger: https://m.me/karim'], [$client->phone, $client->notes]);
    }

    public function test_leads_can_be_filtered_by_recent_changes(): void
    {
        $this->travel(-10)->days();
        [$quiet, $talked] = Lead::factory()->count(2)->create()->all();
        $this->travelBack();
        $talked->logContact(ActivityType::Call, 'Talked', stage: $talked->stage);

        Livewire::test(ListLeads::class)
            ->filterTable('recent')
            ->assertCanSeeTableRecords([$talked])
            ->assertCanNotSeeTableRecords([$quiet]);
    }

    public function test_the_migration_turns_follow_up_dates_of_open_leads_into_tasks(): void
    {
        $user = auth()->user();
        $date = today()->addDays(4);
        [$plain, $talked, $planned, $lost, $undated] = Lead::factory()->count(5)->create()->all();
        $talked->activities()->create(['type' => ActivityType::Call, 'description' => 'Talked', 'next_action' => 'Send price', 'follow_up_date' => $date]);
        $planned->planFollowUp($date, 'Visit the shop');
        $lost->update(['stage' => LeadStage::Lost]);
        DB::table('leads')->where('id', '!=', $undated->id)->update(['next_follow_up_date' => $date->toDateString()]);

        $migration = require database_path('migrations/2026_12_29_223801_turn_lead_follow_up_dates_into_tasks.php');
        $migration->up();
        $migration->up();

        $task = $plain->tasks()->sole();
        $this->assertSame(['Follow up', $user->id, TaskStatus::Pending], [$task->title, $task->assigned_to, $task->status]);
        $this->assertTrue($task->due_at->equalTo($date->copy()->setTime(23, 59)));
        $this->assertSame('Send price', $talked->tasks()->sole()->title);
        $this->assertTrue($talked->tasks()->sole()->interaction->is($talked->communications()->sole()));
        $this->assertSame('Visit the shop', $planned->tasks()->sole()->title);
        $this->assertSame(0, $lost->tasks()->count() + $undated->tasks()->count());
        $this->assertSame(4, DB::table('leads')->whereNotNull('next_follow_up_date')->count());
    }

    public function test_the_migration_keeps_answers_from_the_first_version(): void
    {
        $migration = require database_path('migrations/2026_12_29_150000_extend_leads_into_crm.php');
        $migration->down();

        $id = DB::table('leads')->insertGetId([
            'name' => 'Old lead', 'phone' => '01711111111', 'stage' => 'documents_received', 'branches' => '2', 'staff_count' => '6',
            'current_process' => 'paper', 'current_software' => 'Tally', 'reports_used' => 'Daily sales', 'decision_maker' => 'Owner',
        ]);

        $migration->up();

        $lead = Lead::findOrFail($id);
        $this->assertSame("Branches: 2\nStaff: 6", $lead->business_overview);
        $this->assertSame("Records are kept in: Paper / khata\nCurrent software: Tally\nReports they use or want: Daily sales", $lead->current_process);
        $this->assertSame('Decision maker: Owner', $lead->observations);
        $this->assertSame(LeadStage::RequirementsCollected, $lead->stage);
    }
}
