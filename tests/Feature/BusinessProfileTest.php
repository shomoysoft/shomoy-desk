<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\LeadStage;
use App\Enums\Priority;
use App\Enums\TaskStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\ContactsRelationManager;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Resources\Shared\RequirementsRelationManager;
use App\Filament\Resources\Shared\TasksRelationManager;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Widgets\MyActivities;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Project;
use App\Models\Requirement;
use App\Models\Task;
use App\Models\User;
use App\Services\LeadConverter;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class BusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);

        $this->user = $this->employee(['leads', 'clients'], ['view', 'create', 'edit']);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<int, string>  $sections
     * @param  array<int, string>  $actions
     */
    private function employee(array $sections, array $actions): User
    {
        return User::factory()->withPermissions(array_fill_keys($sections, $actions))->create();
    }

    private function tab(string $manager, Lead|Client $business): Testable
    {
        return Livewire::test($manager, [
            'ownerRecord' => $business->fresh(),
            'pageClass' => $business instanceof Lead ? ViewLead::class : ViewClient::class,
        ]);
    }

    public function test_the_yen_laser_cutting_workflow(): void
    {
        $client = Client::factory()->create([
            'company_name' => 'Yen Laser Cutting', 'business_type' => 'Metal sheet cutting', 'contact_person' => 'Mr. Yen', 'designation' => 'Business Owner',
        ]);
        $colleague = $this->employee(['clients'], ['view']);

        foreach (['Operations Manager' => 'operations', 'Accounts Manager' => 'accounts'] as $designation => $role) {
            $this->tab(ContactsRelationManager::class, $client)
                ->callAction(TestAction::make('create')->table(), data: ['name' => "The {$designation}", 'designation' => $designation, 'role' => $role, 'phone' => '01711000000'])
                ->assertHasNoFormErrors();
        }

        $this->assertSame(3, $client->contacts()->count());
        $this->assertSame('Mr. Yen', $client->refresh()->primaryContact->name);
        $operations = $client->contacts()->where('role', 'operations')->sole();

        $view = Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()]);
        $view->callAction('addInteraction', data: ['subject' => 'Management system', 'description' => 'Wants one system for the workshop'])
            ->assertHasNoFormErrors();
        $view->callAction('addInteraction', data: [
            'type' => 'whatsapp', 'direction' => 'incoming', 'contact_ids' => [$operations->id, $client->primary_contact_id],
            'subject' => 'Inventory calculation', 'description' => 'Buys in KG, sells in KG and square feet', 'our_questions' => 'How is waste counted?',
            'decisions' => 'They send the current sheet',
        ])->assertHasNoFormErrors();

        [$call, $chat] = $client->communications()->oldest('id')->get()->all();
        $this->assertSame([$client->primary_contact_id], $call->contacts->modelKeys());
        $this->assertEqualsCanonicalizing([$operations->id, $client->primary_contact_id], $chat->contacts->modelKeys());
        $this->assertTrue($chat->user->is($this->user));

        $this->tab(TasksRelationManager::class, $client)
            ->callAction(TestAction::make('create')->table(), data: [
                'title' => 'Get the inventory records', 'contact_id' => $operations->id, 'activity_id' => $chat->id,
                'assigned_to' => $colleague->id, 'due_at' => now()->addDays(2)->toDateTimeString(), 'priority' => 'high',
            ])->assertHasNoFormErrors();
        $this->tab(RequirementsRelationManager::class, $client)
            ->callAction(TestAction::make('create')->table(), data: ['title' => 'Stock in KG and square feet', 'contact_id' => $operations->id, 'activity_id' => $chat->id])
            ->assertHasNoFormErrors();

        $task = $client->tasks()->sole();
        $this->assertSame([$colleague->id, $this->user->id, Priority::High], [$task->assigned_to, $task->created_by, $task->priority]);

        // Someone else who gets the client understands the whole relationship from the profile.
        $client->update(['assigned_to' => $colleague->id]);
        $this->actingAs($colleague);
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()
            ->assertSee([
                'Metal sheet cutting', 'Mr. Yen', 'The Accounts Manager', 'Management system', 'Inventory calculation',
                'They send the current sheet', 'Get the inventory records', 'Stock in KG and square feet', $this->user->name,
            ])
            ->assertSeeInOrder(['Inventory calculation', 'Management system']);
        Livewire::test(MyActivities::class)->assertCanSeeTableRecords([$task]);
    }

    public function test_contact_details_stay_the_same_on_the_business_and_its_primary_contact(): void
    {
        $lead = Lead::factory()->create(['name' => 'Karim', 'phone' => '01711111111']);
        $first = $lead->primaryContact;
        $this->assertSame(['Karim', '01711111111'], [$first->name, $first->phone]);

        $lead->update(['whatsapp' => '01822222222']);
        $this->assertSame('01822222222', $first->refresh()->whatsapp);

        $this->tab(ContactsRelationManager::class, $lead)
            ->callAction(TestAction::make('edit')->table($first), data: ['phone' => '01733333333'])
            ->assertHasNoFormErrors();
        $this->assertSame('01733333333', $lead->refresh()->phone);

        // Making someone else primary changes the business but not the first contact.
        $second = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'name' => 'Rahim', 'phone' => '01744444444']);
        $this->assertTrue($lead->refresh()->primaryContact->is($first));
        $this->tab(ContactsRelationManager::class, $lead)->callAction(TestAction::make('makePrimary')->table($second));

        $this->assertSame(['Rahim', '01744444444', null], [$lead->refresh()->name, $lead->phone, $lead->whatsapp]);
        $this->assertSame('Karim', $first->refresh()->name);
        $this->assertSame(2, $lead->contacts()->count());
    }

    public function test_a_primary_contact_needs_a_phone_number(): void
    {
        $lead = Lead::factory()->create();

        $this->tab(ContactsRelationManager::class, $lead)
            ->callAction(TestAction::make('create')->table(), data: ['name' => 'Rahim', 'is_primary' => true])
            ->assertHasFormErrors(['phone' => 'required']);
        $this->tab(ContactsRelationManager::class, $lead)
            ->callAction(TestAction::make('create')->table(), data: ['name' => 'Rahim', 'is_primary' => false])
            ->assertHasNoFormErrors();
        $this->tab(ContactsRelationManager::class, $lead)
            ->assertActionDisabled(TestAction::make('makePrimary')->table($lead->contacts()->where('name', 'Rahim')->sole()));
    }

    public function test_an_inactive_contact_keeps_its_interactions_but_cannot_be_chosen(): void
    {
        $client = Client::factory()->create();
        $manager = Contact::factory()->create(['client_id' => $client->id, 'name' => 'Former Manager']);
        $client->logInteraction(['type' => ActivityType::Call, 'description' => 'Talked about stock'], [$manager->id]);

        $this->tab(ContactsRelationManager::class, $client)
            ->assertActionDisabled(TestAction::make('deactivate')->table($client->primaryContact))
            ->callAction(TestAction::make('deactivate')->table($manager));

        $this->assertFalse($manager->refresh()->is_active);
        $this->tab(InteractionsRelationManager::class, $client)->assertSee('Former Manager');
        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Again', 'contact_ids' => [$manager->id]])
            ->assertHasFormErrors();

        // Correcting the old interaction keeps the person on it.
        $interaction = $client->communications()->sole();
        $this->tab(InteractionsRelationManager::class, $client)
            ->callAction(TestAction::make('edit')->table($interaction), data: ['subject' => 'Stock'])
            ->assertHasNoFormErrors();
        $this->assertSame('Stock', $interaction->refresh()->subject);
        $this->assertSame([$manager->id], $interaction->contacts->modelKeys());
    }

    public function test_only_an_unused_contact_can_be_deleted(): void
    {
        $this->actingAs($this->employee(['clients'], ['view', 'edit', 'delete']));
        $client = Client::factory()->create();
        [$used, $unused] = Contact::factory()->count(2)->create(['client_id' => $client->id])->all();
        $client->logInteraction(['type' => ActivityType::Call, 'description' => 'Talked'], [$used->id]);

        $this->assertFalse(auth()->user()->can('delete', $client->primaryContact));
        $this->assertFalse(auth()->user()->can('delete', $used));
        $this->assertTrue(auth()->user()->can('delete', $unused));
        $this->assertFalse($this->user->can('delete', $unused));
    }

    public function test_an_interaction_can_be_added_from_the_interactions_tab(): void
    {
        foreach ([Lead::factory()->create(), Client::factory()->create()] as $business) {
            $this->tab(InteractionsRelationManager::class, $business)
                ->callAction(TestAction::make('addInteraction')->table(), data: [
                    'description' => 'Asked for a demo',
                    'follow_up_date' => today()->addDays(2)->toDateString(),
                ])
                ->assertHasNoFormErrors()
                ->assertDispatched('profile-updated')
                ->assertSee('Asked for a demo');

            $this->assertSame([$business->primary_contact_id], $business->communications()->sole()->contacts->modelKeys());
        }
    }

    public function test_someone_new_can_be_added_while_recording_an_interaction(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->mountAction('addInteraction')
            ->callAction(TestAction::make('createOption')->schemaComponent('contact_ids'), data: ['name' => 'Mr. Newcomer'])
            ->assertHasNoFormErrors()
            ->fillForm(['description' => 'Introduced himself'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertEqualsCanonicalizing(
            [$client->primaryContact->name, 'Mr. Newcomer'],
            $client->communications()->sole()->contacts->pluck('name')->all(),
        );
    }

    public function test_contacts_of_another_business_cannot_be_added_to_an_interaction(): void
    {
        $client = Client::factory()->create();
        $stranger = Client::factory()->create()->primaryContact;

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Hello', 'contact_ids' => [$stranger->id]])
            ->assertHasFormErrors();

        $this->assertSame(0, $client->logInteraction(['type' => ActivityType::Call, 'description' => 'Hello'], [$stranger->id])->contacts()->count());
    }

    public function test_a_follow_up_date_on_a_client_interaction_becomes_an_activity(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Asked for a price', 'next_action' => 'Send the quotation', 'follow_up_date' => today()->addDays(3)->toDateString()])
            ->assertHasNoFormErrors();

        $task = $client->tasks()->sole();
        $this->assertSame(['Send the quotation', $this->user->id, $client->primary_contact_id], [$task->title, $task->assigned_to, $task->contact_id]);
        $this->assertTrue($task->interaction->is($client->communications()->sole()));
        $this->assertTrue($client->nextFollowUpAt()->isSameDay(today()->addDays(3)));
    }

    public function test_changing_a_task_on_the_overview_refreshes_the_next_task(): void
    {
        $lead = Lead::factory()->create();
        $task = $lead->planFollowUp(today()->addDays(5), assignee: $this->user);

        $this->tab(TasksRelationManager::class, $lead)
            ->callAction(TestAction::make('edit')->table($task), data: ['due_at' => today()->addDays(2)->setTime(10, 0)->toDateTimeString()])
            ->assertHasNoFormErrors()
            ->assertDispatched('profile-updated');

        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()
            ->assertSee('Next task '.today()->addDays(2)->format('d M Y'));
    }

    public function test_attachments_open_for_people_who_can_open_the_client(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('addInteraction', data: ['description' => 'Sent the sheet', 'files' => [UploadedFile::fake()->image('stock.jpg')]])
            ->assertHasNoFormErrors();

        $file = $client->communications()->sole()->attachments()->sole();
        $this->assertSame(['stock.jpg', $client->id], [$file->file_name, $file->client_id]);
        $this->get($file->viewUrl())->assertOk();

        $this->actingAs($this->employee(['clients'], ['view', 'edit']))->get($file->viewUrl())->assertForbidden();
    }

    public function test_activities_are_listed_by_progress_and_completed_ones_are_kept(): void
    {
        $this->actingAs($this->employee(['clients'], ['view', 'edit', 'delete']));
        $client = Client::factory()->create();
        $overdue = Task::factory()->create(['client_id' => $client->id, 'due_at' => now()->subDay(), 'priority' => 'urgent']);
        $upcoming = Task::factory()->create(['client_id' => $client->id]);

        $this->tab(TasksRelationManager::class, $client)
            ->assertCanSeeTableRecords([$overdue, $upcoming], inOrder: true)
            ->assertSee('overdue-row')
            ->set('activeTab', 'overdue')->assertCanSeeTableRecords([$overdue])->assertCanNotSeeTableRecords([$upcoming])
            ->set('activeTab', 'upcoming')->assertCanSeeTableRecords([$upcoming])->assertCanNotSeeTableRecords([$overdue])
            ->callAction(TestAction::make('complete')->table($upcoming), data: ['completion_notes' => 'Received by email'])
            ->set('activeTab', 'completed')->assertCanSeeTableRecords([$upcoming])->assertCanNotSeeTableRecords([$overdue]);

        $upcoming->refresh();
        $this->assertSame([TaskStatus::Completed, 'Received by email'], [$upcoming->status, $upcoming->completion_notes]);
        $this->assertNotNull($upcoming->completed_at);
        $this->assertSame(0, $client->communications()->count());
        $this->assertFalse(auth()->user()->can('delete', $upcoming));
        $this->assertTrue(auth()->user()->can('delete', $overdue));
        $this->assertTrue($client->activities()->where('description', "Task completed: {$upcoming->title}")->exists());

        $upcoming->update(['status' => TaskStatus::InProgress]);
        $this->assertNull($upcoming->completed_at);
    }

    public function test_a_finished_task_can_also_be_saved_as_an_interaction(): void
    {
        $client = Client::factory()->create();
        $lead = Lead::factory()->create();
        $planned = $lead->planFollowUp(today()->addDays(5));

        foreach ([$client, $lead] as $business) {
            $task = Task::factory()->create([
                'client_id' => $business instanceof Client ? $business->id : null,
                'lead_id' => $business instanceof Lead ? $business->id : null,
                'contact_id' => $business->primary_contact_id,
                'title' => 'Ask how sales are recorded',
            ]);
            $data = ['save_interaction' => true, 'interaction_type' => 'whatsapp'];

            $this->tab(TasksRelationManager::class, $business)
                ->callAction(TestAction::make('complete')->table($task), data: $data)
                ->assertHasFormErrors(['completion_notes' => 'required']);
            $this->assertSame(TaskStatus::Pending, $task->refresh()->status);

            $this->tab(TasksRelationManager::class, $business)
                ->callAction(TestAction::make('complete')->table($task), data: [...$data, 'completion_notes' => 'In a paper ledger'])
                ->assertHasNoFormErrors()
                ->assertDispatched('profile-updated');

            $interaction = $business->communications()->sole();
            $this->assertSame(
                [ActivityType::WhatsApp, 'Ask how sales are recorded', 'In a paper ledger', [$business->primary_contact_id]],
                [$interaction->type, $interaction->subject, $interaction->description, $interaction->contacts->modelKeys()],
            );
            $this->assertSame([TaskStatus::Completed, 'In a paper ledger'], [$task->refresh()->status, $task->completion_notes]);
        }

        $this->assertSame(LeadStage::Contacted, $lead->refresh()->stage);
        $this->assertTrue($lead->nextTask->is($planned));
    }

    public function test_finishing_a_task_does_not_reopen_a_lost_lead(): void
    {
        $lead = Lead::factory()->create(['stage' => LeadStage::Lost, 'lost_reason' => 'Too expensive']);
        $task = Task::factory()->create(['client_id' => null, 'lead_id' => $lead->id]);

        $this->tab(TasksRelationManager::class, $lead)
            ->callAction(TestAction::make('complete')->table($task), data: ['save_interaction' => true, 'interaction_type' => 'call', 'completion_notes' => 'Still not interested'])
            ->assertHasNoFormErrors();

        $this->assertSame(1, $lead->communications()->count());
        $this->assertSame([LeadStage::Lost, 'Too expensive'], [$lead->refresh()->stage, $lead->lost_reason]);
    }

    public function test_an_assigned_person_without_access_to_the_client_cannot_add_an_interaction(): void
    {
        $client = Client::factory()->create();
        $task = Task::factory()->create(['client_id' => $client->id, 'assigned_to' => ($helper = User::factory()->create())->id]);

        $this->actingAs($helper);
        Livewire::test(ListTasks::class)
            ->mountAction(TestAction::make('complete')->table($task))
            ->assertFormFieldHidden('save_interaction')
            ->fillForm(['save_interaction' => true, 'interaction_type' => 'call', 'completion_notes' => 'Done'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(TaskStatus::Completed, $task->refresh()->status);
        $this->assertSame(0, $client->communications()->count());
    }

    public function test_activities_can_be_filtered(): void
    {
        $client = Client::factory()->create();
        $colleague = User::factory()->create();
        $match = Task::factory()->create(['client_id' => $client->id, 'assigned_to' => $colleague->id, 'priority' => 'high', 'status' => 'in_progress', 'due_at' => now()->addDays(3)]);
        $other = Task::factory()->create(['client_id' => $client->id, 'assigned_to' => $this->user->id, 'priority' => 'low', 'due_at' => now()->addDays(9)]);

        $filters = [
            'assigned_to' => $colleague->id, 'priority' => 'high', 'status' => 'in_progress',
            'due' => ['from' => today()->addDay()->toDateString(), 'until' => today()->addDays(4)->toDateString()],
        ];

        foreach ($filters as $filter => $value) {
            Livewire::test(ListTasks::class)
                ->assertCanSeeTableRecords([$match, $other])
                ->filterTable($filter, $value)
                ->assertCanSeeTableRecords([$match])->assertCanNotSeeTableRecords([$other]);
        }
    }

    public function test_an_assigned_person_reports_progress_without_reaching_the_client(): void
    {
        $client = Client::factory()->create(['company_name' => 'Hidden Ltd', 'phone' => '01555000111']);
        $task = Task::factory()->create(['client_id' => $client->id, 'assigned_to' => ($helper = User::factory()->create())->id]);
        $unrelated = Task::factory()->create(['client_id' => $client->id]);

        $this->actingAs($helper);
        $this->get('/activities')->assertRedirect('/tasks');
        $this->get('/tasks')->assertOk()->assertSee('Hidden Ltd')
            ->assertDontSee(ClientResource::getUrl('view', ['record' => $client]))->assertDontSee('01555000111');
        Livewire::test(ListTasks::class)
            ->assertCanSeeTableRecords([$task])->assertCanNotSeeTableRecords([$unrelated])
            ->assertActionHidden(TestAction::make('edit')->table($task))
            ->callAction(TestAction::make('changeStatus')->table($task), data: ['status' => 'in_progress'])
            ->assertHasNoFormErrors();

        $this->assertSame(TaskStatus::InProgress, $task->refresh()->status);
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertNotFound();
        $this->assertFalse($helper->can('progress', $unrelated));

        $this->actingAs(User::factory()->create())->get(TaskResource::getUrl('index'))->assertForbidden();
    }

    public function test_records_follow_the_permissions_on_their_client(): void
    {
        $client = Client::factory()->create();
        $records = [
            $client->primaryContact,
            Task::factory()->create(['client_id' => $client->id]),
            Requirement::factory()->create(['client_id' => $client->id]),
            $client->logInteraction(['type' => ActivityType::Call, 'description' => 'Talked']),
        ];
        $viewer = $this->employee(['clients'], ['view']);
        $outsider = $this->employee(['clients'], ['view', 'edit', 'delete']);
        $leadsOnly = $this->employee(['leads'], ['view', 'edit', 'delete']);

        foreach ($records as $record) {
            $this->assertTrue($this->user->can('update', $record));
            foreach ([$outsider, $leadsOnly] as $stranger) {
                $this->assertFalse($stranger->can('view', $record));
                $this->assertFalse($stranger->can('update', $record));
            }
        }

        $client->update(['assigned_to' => $viewer->id]);
        $this->actingAs($viewer);
        foreach ($records as $record) {
            $this->assertTrue($viewer->can('view', $record->fresh()));
            $this->assertFalse($viewer->can('update', $record->fresh()));
        }
        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])->assertActionHidden('addInteraction');
        $this->tab(InteractionsRelationManager::class, $client)->assertOk()->assertActionHidden(TestAction::make('addInteraction')->table());
        foreach ([ContactsRelationManager::class, TasksRelationManager::class, RequirementsRelationManager::class] as $manager) {
            $this->tab($manager, $client)->assertOk()->assertActionHidden(TestAction::make('create')->table());
        }
    }

    public function test_an_employee_finds_a_business_by_any_of_its_contacts(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Karim Traders']);
        Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'name' => 'Shafiq Accounts']);

        $this->assertCount(1, LeadResource::getGlobalSearchResults('Shafiq'));
        $this->actingAs($this->employee(['leads'], ['view']));
        $this->assertCount(0, LeadResource::getGlobalSearchResults('Shafiq'));
    }

    public function test_a_requirement_goes_into_the_summary_without_its_internal_notes(): void
    {
        $lead = Lead::factory()->create();

        $this->tab(RequirementsRelationManager::class, $lead)
            ->callAction(TestAction::make('create')->table(), data: ['title' => 'Automated invoicing'])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('edit')->table($lead->requirements()->sole()), data: ['notes' => 'SECRET'])
            ->assertHasNoFormErrors();
        $this->assertSame('SECRET', $lead->requirements()->sole()->notes);
        $this->assertSame(LeadStage::New, $lead->refresh()->stage);
        $this->assertStringContainsString('• Automated invoicing', $lead->whatsappSummary());
        $this->assertStringNotContainsString('SECRET', $lead->whatsappSummary());
    }

    public function test_converting_a_lead_hands_over_contacts_activities_and_requirements(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Yen Laser Cutting', 'business_type' => 'Metal cutting', 'whatsapp' => '01822222222']);
        $manager = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id]);
        $task = Task::factory()->create(['client_id' => null, 'lead_id' => $lead->id]);
        $requirement = Requirement::factory()->create(['client_id' => null, 'lead_id' => $lead->id]);

        $client = LeadConverter::convert($lead, ['company_name' => 'Yen Laser Cutting', 'project_name' => 'ERP'])->client->fresh();

        $this->assertSame('Metal cutting', $client->business_type);
        $this->assertEqualsCanonicalizing([$lead->primary_contact_id, $manager->id], $client->contacts()->pluck('id')->all());
        $this->assertSame($lead->primary_contact_id, $client->primary_contact_id);
        $this->assertSame('01822222222', $client->primaryContact->whatsapp);
        $this->assertSame([$client->id, $client->id], [$task->refresh()->client_id, $requirement->refresh()->client_id]);
        $this->assertSame($client->id, Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id])->client_id);
    }

    public function test_converting_into_an_existing_client_does_not_list_the_same_person_twice(): void
    {
        $client = Client::factory()->create(['contact_person' => 'Karim', 'phone' => '+880 1711-222333']);
        $lead = Lead::factory()->create(['name' => 'karim', 'phone' => '01711222333']);
        $manager = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'phone' => '01799999999']);
        $lead->logContact(ActivityType::Call, 'Talked', today()->addDay(), contactIds: [$lead->primary_contact_id]);

        LeadConverter::convert($lead, ['client_id' => $client->id, 'project_name' => 'POS']);

        $this->assertSame(['Karim', $manager->name], $client->contacts()->orderBy('id')->pluck('name')->all());
        $this->assertSame('Karim', $client->fresh()->primaryContact->name);
        $this->assertTrue(LeadConverter::matchingClient(Lead::factory()->create(['phone' => '01799999999']))->is($client));

        // The conversation still names the person, even after the lead is deleted.
        $lead->fresh()->delete();
        $this->assertSame(['karim'], $client->communications()->sole()->contacts->pluck('name')->all());
    }

    public function test_a_business_with_history_cannot_be_deleted(): void
    {
        $this->actingAs($this->employee(['leads', 'clients'], ['view', 'edit', 'delete']));
        $delete = fn (Lead|Client $business) => Livewire::test($business instanceof Lead ? EditLead::class : EditClient::class, ['record' => $business->getRouteKey()]);
        $used = [Lead::factory()->create(), Client::factory()->create()];
        $used[0]->logContact(ActivityType::Call, 'Talked', today()->addDay());
        Requirement::factory()->create(['client_id' => $used[1]->id]);

        foreach ($used as $business) {
            $delete($business)->assertActionDisabled('delete');
        }
        foreach ([Lead::factory()->withFollowUp(today())->create(), Client::factory()->create()] as $business) {
            $contact = $business->primaryContact;
            $delete($business)->callAction('delete');
            $this->assertModelMissing($business);
            $this->assertModelMissing($contact);
        }

        $this->expectException(QueryException::class);
        $used[1]->delete();
    }

    public function test_conversations_survive_when_their_project_is_deleted(): void
    {
        $lead = Lead::factory()->create();
        $lead->logContact(ActivityType::Call, 'Agreed on the price', today()->addDay());
        $project = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS']);
        $client = $project->client;

        $project->delete();

        $this->assertSame(0, Project::count());
        $this->assertSame('Agreed on the price', $client->communications()->sole()->description);
    }

    public function test_the_migration_turns_contact_persons_into_contacts(): void
    {
        $project = Project::factory()->create();
        DB::table('leads')->delete();
        DB::table('clients')->update(['primary_contact_id' => null]);
        DB::table('contacts')->delete();
        $client = fn (array $data) => DB::table('clients')->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);
        $lead = fn (array $data) => DB::table('leads')->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);
        $full = $client(['company_name' => 'Karim Traders', 'contact_person' => 'Karim', 'designation' => 'Owner', 'phone' => '01711111111', 'email' => 'k@example.com']);
        $phoneOnly = $client(['company_name' => 'Phone Only', 'phone' => '01722222222']);
        $empty = $client(['company_name' => 'Nobody']);
        $converted = $lead(['name' => 'Karim', 'phone' => '01711111111', 'whatsapp' => '01733333333', 'client_id' => $full, 'project_id' => $project->id, 'business_type' => 'Shop']);
        $second = $lead(['name' => 'Rahim', 'phone' => '01744444444', 'client_id' => $full]);
        $open = $lead(['name' => 'Selim', 'phone' => '01755555555', 'email' => 's@example.com']);

        $migration = require database_path('migrations/2026_12_29_180100_copy_contact_persons_into_contacts.php');
        $migration->up();
        $total = Contact::count();
        $migration->up();
        $this->assertSame($total, Contact::count());

        $karim = Client::find($full)->primaryContact;
        $this->assertSame(['Karim', 'Owner', '01711111111', '01733333333', 'k@example.com'], [$karim->name, $karim->designation, $karim->phone, $karim->whatsapp, $karim->email]);
        $this->assertTrue(Lead::find($converted)->primaryContact->is($karim));
        $this->assertSame(['Karim', 'Rahim'], Client::find($full)->contacts()->orderBy('id')->pluck('name')->all());
        $this->assertSame('Rahim', Lead::find($second)->primaryContact->name);
        $this->assertSame('Shop', Client::find($full)->business_type);
        $this->assertSame('Phone Only', Client::find($phoneOnly)->primaryContact->name);
        $this->assertNull(Client::find($empty)->primary_contact_id);
        $this->assertSame(['Selim', 's@example.com'], [Lead::find($open)->primaryContact->name, Lead::find($open)->primaryContact->email]);
        $this->assertSame(0, Activity::whereNotNull('lead_id')->count());
    }
}
