<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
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
use Filament\Support\Facades\FilamentColor;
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
        $lead = Lead::factory()->contacted()->create(['business_name' => 'Karim Traders', 'business_overview' => '<b>Two shops</b>', 'solution_needed' => 'Due tracking']);
        $lead->planSchedule(ActivityType::OnlineMeeting, now()->addDay(), "<i>Show</i>\nthe demo");

        $this->get(LeadResource::getUrl('index'))->assertOk();
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee(['Business information', 'Contact information', 'Karim Traders', 'Due tracking', 'First call', 'Google Meet', 'Client documents', 'Status: Contacted'])
            ->assertSee('<b>Two shops</b>')
            ->assertSee('<i>Show</i>')
            ->assertDontSee(['Discovery', 'Business understanding', 'Add task', 'Overdue', 'Documents to ask for', 'Earlier notes']);
        $this->get(LeadResource::getUrl('edit', ['record' => $lead]))->assertOk();
        $this->get(CallGuide::getUrl())->assertOk()->assertSee('Never end a call without a next date');
    }

    public function test_a_new_lead_needs_only_a_name_and_a_phone_number(): void
    {
        Livewire::test(ListLeads::class)
            ->callAction('create', data: ['name' => 'Karim', 'phone' => '01711111111'])
            ->assertHasNoFormErrors();

        $lead = Lead::sole();
        $this->assertSame(LeadStage::New, $lead->stage);
        $this->assertSame([null, null, null, 0], [$lead->business_overview, $lead->budget, $lead->deadline, $lead->communications()->count()]);
    }

    public function test_a_lead_can_have_a_business_name_without_a_contact_person(): void
    {
        $add = fn (array $data) => Livewire::test(ListLeads::class)->callAction('create', data: ['phone' => '01711111111', ...$data]);

        $add([])->assertHasFormErrors(['business_name' => 'required_without', 'name' => 'required_without']);
        $add(['business_name' => 'Karim Traders'])->assertHasNoFormErrors();

        $lead = Lead::sole();
        $this->assertSame(['', 'Karim Traders', 'Karim Traders'], [$lead->name, $lead->label(), $lead->primaryContact->name]);

        // The business name is not mistaken for a person when the business is renamed.
        $lead->update(['business_name' => 'Karim & Sons', 'phone' => '01722222222']);
        $this->assertSame(['', 'Karim & Sons'], [$lead->refresh()->name, $lead->primaryContact->name]);
    }

    public function test_the_name_of_the_contact_person_can_be_cleared(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Karim Traders', 'name' => 'Karim', 'phone' => '01711111111']);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction(TestAction::make('editContact')->schemaComponent('contact', 'infolist'), data: ['name' => null])
            ->assertHasNoFormErrors();

        $this->assertSame(['', 'Karim Traders', '+8801711111111'], [$lead->refresh()->name, $lead->primaryContact->name, $lead->primaryContact->phone]);
        $this->assertSame(1, $lead->contacts()->count());

        // Changing something else later does not bring it back either.
        $lead->update(['phone' => '01722222222']);
        $this->assertSame(['', '+8801722222222'], [$lead->refresh()->name, $lead->primaryContact->phone]);
    }

    public function test_the_lead_information_is_saved_and_older_answers_are_kept(): void
    {
        $lead = Lead::factory()->create(['interest' => 'Website, Mobile App', 'problems' => 'Dues are forgotten', 'required_features' => 'Print invoices']);
        $data = [
            'business_name' => 'Karim Traders', 'business_type' => 'Wholesale shop', 'business_overview' => 'Two shops', 'solution_needed' => 'Stock software',
            'budget' => '50,000', 'deadline' => 'Before Eid', 'email' => 'karim@example.com', 'address' => 'Mirpur, Dhaka', 'whatsapp' => '+8801822222222',
        ];
        $edit = fn (array $data) => Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->fillForm($data)->call('save');

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->assertSchemaStateSet(['interest' => ['Website', 'Mobile App']]);
        $edit([...$data, 'interest' => ['Website', 'AI Automation']])->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame($data, $lead->only(array_keys($data)));
        $this->assertSame([['Website', 'AI Automation'], 'Website, AI Automation'], [$lead->services(), $lead->interest]);
        $this->assertSame(['Dues are forgotten', 'Print invoices'], [$lead->problems, $lead->required_features]);
        $this->assertTrue($lead->assignee->is(auth()->user()));
        $this->assertSame('https://wa.me/8801822222222', $lead->whatsappUrl());

        $edit(['budget' => null, 'deadline' => null, 'interest' => []])->assertHasNoFormErrors();
        $this->assertSame([null, null, []], [$lead->refresh()->budget, $lead->deadline, $lead->services()]);
        $edit(['interest' => [str_repeat('a', 200), str_repeat('b', 200)]])->assertHasFormErrors(['interest']);
    }

    public function test_every_interaction_is_saved_separately_and_listed_newest_first(): void
    {
        $lead = Lead::factory()->create();
        $types = ['meeting', 'online_meeting', 'call', 'whatsapp', 'email', 'other'];

        foreach ($types as $i => $type) {
            Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
                ->callAction(TestAction::make('addInteraction')->table(), data: [
                    'type' => $type, 'happened_at' => now()->subDays(9 - $i)->startOfMinute()->toDateTimeString(), 'subject' => "Title {$type}", 'description' => "Notes {$type}",
                ])
                ->assertHasNoFormErrors()
                ->assertDispatched('profile-updated');
        }

        $records = $lead->communications()->latest('happened_at')->get();
        $this->assertSame(array_reverse($types), $records->map(fn (Activity $record) => $record->type->value)->all());
        $this->assertSame(['Title other', 'Notes other', auth()->id()], [$records[0]->subject, $records[0]->description, $records[0]->user_id]);
        $this->assertTrue($records[0]->happened_at->equalTo(now()->subDays(4)->startOfMinute()));
        $this->assertSame(LeadStage::Contacted, $lead->refresh()->stage);
        Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->assertCanSeeTableRecords($records, inOrder: true);
    }

    public function test_an_interaction_needs_a_title_notes_and_a_date_that_has_passed(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('addInteraction')->table(), data: ['subject' => '', 'description' => '', 'happened_at' => now()->addDays(2)->toDateTimeString()])
            ->assertHasFormErrors(['subject' => 'required', 'description' => 'required', 'happened_at']);

        $this->assertSame(0, $lead->communications()->count());
    }

    public function test_the_status_is_changed_in_the_list(): void
    {
        [$lead, $other] = Lead::factory()->count(2)->create()->all();

        Livewire::test(ListLeads::class)->set('activeTab', 'new')
            ->call('updateTableColumnState', 'stage', (string) $lead->id, 'interested')
            ->assertNotified()
            // The lead moved to another tab.
            ->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$lead])
            ->set('activeTab', 'interested')->assertCanSeeTableRecords([$lead])->assertCanNotSeeTableRecords([$other])
            ->call('updateTableColumnState', 'stage', (string) $lead->id, 'nonsense');
        $this->assertSame([LeadStage::Interested, LeadStage::New], [$lead->refresh()->stage, $other->refresh()->stage]);
        $this->assertTrue($lead->activities()->where('description', 'Lead status changed to Interested')->exists());

        $list = Livewire::test(ListLeads::class)->call('updateTableColumnState', 'stage', (string) $lead->id, 'negotiation');
        $this->assertArrayHasKey('negotiation', $list->instance()->getCachedTabs());
        $this->assertArrayNotHasKey('interested', $list->instance()->getCachedTabs());
        $list->assertSeeHtml("'activeTab', 'negotiation'")->assertDontSeeHtml("'activeTab', 'interested'");

        $viewer = User::factory()->withPermissions(['leads' => ['view']])->create();
        $lead->update(['assigned_to' => $viewer->id]);
        $this->actingAs($viewer);
        Livewire::test(ListLeads::class)->call('updateTableColumnState', 'stage', (string) $lead->id, 'won');
        $this->assertSame(LeadStage::Negotiation, $lead->refresh()->stage);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertSee('Business information')
            ->assertActionHidden('status_won')
            ->assertDontSeeHtml('editBusiness');
    }

    public function test_the_status_is_changed_on_the_lead_page(): void
    {
        $lead = Lead::factory()->contacted()->withFollowUp(now()->addDay())->create();
        $page = Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]);

        $page->callAction('status_new')->assertDispatched('profile-updated')->assertSee('Status: Not Contacted');
        $this->assertSame(LeadStage::New, $lead->refresh()->stage);
        $this->assertTrue($lead->activities()->planned()->exists());

        $page->callAction('status_lost', data: ['lost_reason' => 'Budget too low', 'cancel_plans' => true])->assertHasNoFormErrors();
        $this->assertSame([LeadStage::Lost, 'Budget too low'], [$lead->refresh()->stage, $lead->lost_reason]);
        $this->assertFalse($lead->activities()->planned()->exists());

        $page->callAction('status_won');
        $this->assertSame([LeadStage::Won, null], [$lead->refresh()->stage, $lead->lost_reason]);
    }

    public function test_each_section_of_the_lead_page_is_edited_on_its_own(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $lead = Lead::factory()->create(['name' => 'Karim', 'phone' => '01711111111', 'business_name' => 'Karim Traders', 'interest' => 'Website', 'notes' => 'Old note', 'budget' => '50,000']);
        $colleague = User::factory()->create();
        $edit = fn (string $section, array $data) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction(TestAction::make('edit'.ucfirst($section))->schemaComponent($section, schema: 'infolist'), data: $data);

        $edit('business', ['business_type' => 'Shop', 'interest' => ['Website', 'Mobile App'], 'notes' => 'New note'])->assertHasNoFormErrors()->assertDispatched('profile-updated');
        $this->assertSame(['Karim', '+8801711111111', 'Karim Traders', 'Shop', 'Website, Mobile App', 'New note', '50,000'],
            array_values($lead->refresh()->only(['name', 'phone', 'business_name', 'business_type', 'interest', 'notes', 'budget'])));

        $edit('contact', ['phone' => null])->assertHasFormErrors(['phone' => 'required_without_all']);
        $edit('contact', ['name' => 'Rahim', 'phone' => '01722222222', 'address' => 'Mirpur'])->assertHasNoFormErrors();
        $this->assertSame(['Rahim', '+8801722222222', 'Mirpur', 'Shop'], array_values($lead->refresh()->only(['name', 'phone', 'address', 'business_type'])));
        $this->assertSame('+8801722222222', $lead->primaryContact->phone);

        $edit('business', ['business_name' => null])->assertHasNoFormErrors();
        // The person is the only name left now.
        $edit('contact', ['name' => null])->assertHasFormErrors(['name' => 'required']);

        $edit('status', ['stage' => 'lost', 'lost_reason' => 'Too expensive', 'source' => 'referral', 'assigned_to' => $colleague->id])->assertHasNoFormErrors();
        $this->assertSame([LeadStage::Lost, 'Too expensive', 'referral', $colleague->id],
            [$lead->refresh()->stage, $lead->lost_reason, $lead->source->value, $lead->assigned_to]);
    }

    public function test_requirements_are_collected_on_their_own_tab(): void
    {
        $lead = Lead::factory()->create(['problems' => 'Dues are forgotten', 'budget' => '50,000']);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertSeeInOrder(['Overview', 'Meetings', 'Requirements', 'Contacts', 'Documents'])
            ->callAction(TestAction::make('editRequirements')->schemaComponent('requirements', 'infolist'), data: ['required_features' => '<b>Print</b> invoices'])
            ->assertHasNoFormErrors()
            ->assertSee(['Dues are forgotten', '<b>Print</b> invoices'])
            ->assertDontSeeHtml('<b>Print</b>');

        $this->assertSame(['Dues are forgotten', '<b>Print</b> invoices', '50,000'], array_values($lead->refresh()->only(['problems', 'required_features', 'budget'])));
    }

    public function test_every_status_has_its_own_colour(): void
    {
        $this->get(LeadResource::getUrl('index'))->assertOk();
        $colors = array_map(fn (LeadStage $stage) => $stage->getColor(), LeadStage::cases());

        $this->assertSame($colors, array_values(array_unique($colors)));
        $this->assertSame([], array_diff($colors, array_keys(FilamentColor::getColors())));
    }

    public function test_upcoming_lists_every_lead_with_a_planned_contact(): void
    {
        $new = Lead::factory()->create();
        $contacted = Lead::factory()->contacted()->create();
        $planned = Lead::factory()->withFollowUp(now()->addDay())->create();
        $both = Lead::factory()->contacted()->withFollowUp(now()->addWeek())->create();
        // A date that has passed waits until somebody completes or moves it.
        $passed = Lead::factory()->contacted()->withFollowUp(now()->subDays(3))->create();
        Lead::query()->whereKey([$contacted->id, $both->id, $passed->id])->update(['stage' => LeadStage::Contacted]);

        Livewire::test(ListLeads::class)->set('activeTab', 'upcoming')
            ->assertCanSeeTableRecords([$passed, $planned, $both], inOrder: true)
            ->assertCanNotSeeTableRecords([$new, $contacted]);
        Livewire::test(LeadStats::class)->assertSeeInOrder(['Total leads', '5', 'Not Contacted', '2', 'Contacted', '3', 'Upcoming', '3']);
    }

    public function test_talking_again_reopens_a_lead_that_was_lost(): void
    {
        $lead = Lead::factory()->create(['stage' => LeadStage::Lost, 'lost_reason' => 'Budget too low']);
        Livewire::test(ListLeads::class)->assertSee('Lost: Budget too low');

        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Called back']);

        $this->assertSame([LeadStage::Contacted, null], [$lead->refresh()->stage, $lead->lost_reason]);
    }

    public function test_the_list_shows_services_contact_and_next_date(): void
    {
        $lead = Lead::factory()->create(['name' => 'Karim', 'business_name' => 'Karim Traders', 'phone' => '01711111111', 'interest' => 'Mobile App, Website']);
        $lead->planSchedule(ActivityType::Meeting, $at = now()->addDay()->startOfMinute());

        Livewire::test(ListLeads::class)
            ->assertTableColumnStateSet('business_name', 'Karim Traders', $lead)
            ->assertTableColumnStateSet('name', 'Karim', $lead)
            ->assertTableColumnHasDescription('name', '+8801711111111', $lead)
            ->assertTableColumnStateSet('interest', ['Mobile App', 'Website'], $lead)
            ->assertSee('Service they need')
            ->assertTableColumnStateSet('stage', LeadStage::New, $lead)
            ->assertSee(['Mobile App', 'Website', $at->format('d M Y, h:i A')])
            ->assertDontSee(['Overdue', 'No next task', 'Waiting for papers'])
            ->searchTable('Website')->assertCanSeeTableRecords([$lead])
            ->searchTable('01711111111')->assertCanSeeTableRecords([$lead])
            ->searchTable('Nobody')->assertCanNotSeeTableRecords([$lead]);
    }

    public function test_the_list_cuts_names_and_notes_after_fifty_characters(): void
    {
        $long = fn (string $letter) => str_repeat($letter, 50).'END';
        $lead = Lead::factory()->create(['name' => $long('p'), 'business_name' => $long('b'), 'interest' => null, 'solution_needed' => $long('s'), 'notes' => $long('n')]);

        Livewire::test(ListLeads::class)
            ->assertTableColumnFormattedStateSet('business_name', str_repeat('b', 50).'...', $lead)
            ->assertTableColumnFormattedStateSet('name', str_repeat('p', 50).'...', $lead)
            ->assertTableColumnStateSet('client_notes', str_repeat('n', 50).'...', $lead)
            // Without a service, the list says what they asked for.
            ->assertTableColumnStateSet('interest', str_repeat('s', 50).'...', $lead);
    }

    public function test_communications_hide_system_entries_until_asked(): void
    {
        $lead = Lead::factory()->create();
        $call = $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked']);
        $system = $lead->activities()->where('type', ActivityType::System)->sole();

        Livewire::test(InteractionsRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->assertCanSeeTableRecords([$call])
            ->assertCanNotSeeTableRecords([$system])
            ->filterTable('show', 'all')
            ->assertCanSeeTableRecords([$call, $system]);
    }

    public function test_documents_are_uploaded_with_a_title_and_an_optional_note(): void
    {
        $lead = Lead::factory()->create();
        $files = fn () => Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class]);
        $upload = fn (array $data) => $files()->callAction(TestAction::make('uploadFiles')->table(), data: $data);

        $upload(['files' => [UploadedFile::fake()->image('memo.jpg')]])->assertHasFormErrors(['title' => 'required']);
        $upload(['files' => [UploadedFile::fake()->image('price.jpg')], 'title' => 'Price list'])->assertHasNoFormErrors();
        $upload([
            'files' => [UploadedFile::fake()->image('memo-1.jpg'), UploadedFile::fake()->image('memo-2.jpg')],
            'title' => 'June memo', 'description' => 'From the Mirpur shop',
        ])->assertHasNoFormErrors();

        $documents = $lead->documents()->oldest('id')->get();
        $this->assertSame(['Price list', 'June memo (1)', 'June memo (2)'], $documents->pluck('title')->all());
        $this->assertSame([null, 'From the Mirpur shop', 'From the Mirpur shop'], $documents->pluck('description')->all());
        $this->assertSame('price.jpg', $documents[0]->file_name);
        $documents->each(fn (Document $document) => Storage::disk(Document::DISK)->assertExists($document->file_path));
        $this->assertSame(2, $lead->activities()->where('type', ActivityType::Document)->count());

        $files()->assertCanSeeTableRecords($documents)->assertSee(['From the Mirpur shop', today()->format('d M Y')])
            ->callAction(TestAction::make('edit')->table($documents[0]), data: ['title' => 'Renamed'])
            ->assertHasNoFormErrors()
            ->assertActionHidden(TestAction::make('delete')->table($documents[0]));
        $this->assertSame('Renamed', $documents[0]->refresh()->title);
    }

    public function test_html_files_are_rejected(): void
    {
        $lead = Lead::factory()->create();

        Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class])
            ->callAction(TestAction::make('uploadFiles')->table(), data: [
                'title' => 'Page', 'files' => [UploadedFile::fake()->createWithContent('page.html', '<html><script>1</script></html>')],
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
        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Agreed on the price', 'client_notes' => 'Wants it before Eid']);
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
            ->assertActionHidden('whatsappChat');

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
        $talked->recordInteraction(['type' => ActivityType::Note, 'description' => 'Talked']);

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
        $planned->tasks()->create(['title' => 'Visit the shop', 'due_at' => $date]);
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
