<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\ProjectStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\ContactsRelationManager;
use App\Filament\Resources\Shared\InteractionsRelationManager;
use App\Filament\Widgets\FollowUps;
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

    public function test_someone_who_gets_a_client_understands_the_relationship_from_the_profile(): void
    {
        $client = Client::factory()->create(['company_name' => 'Yen Laser Cutting', 'business_type' => 'Metal sheet cutting', 'contact_person' => 'Mr. Yen']);
        $colleague = $this->employee(['clients'], ['view']);
        $this->tab(ContactsRelationManager::class, $client)
            ->callAction(TestAction::make('create')->table(), data: ['name' => 'The Accounts Manager', 'role' => 'accounts', 'phone' => '01711000000'])
            ->assertHasNoFormErrors();

        $view = Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()]);
        $view->callAction('addInteraction', data: ['subject' => 'Management system', 'description' => 'Wants one system for the workshop', 'happened_at' => now()->subDay()->toDateTimeString()])
            ->assertHasNoFormErrors();
        $view->callAction('addInteraction', data: ['type' => 'whatsapp', 'subject' => 'Inventory calculation', 'description' => 'Buys in KG'])
            ->assertHasNoFormErrors();
        $view->callAction('planSchedule', data: [
            'method' => 'meeting', 'date' => today()->addDays(2)->toDateString(), 'time' => '15:00', 'agenda' => 'See the workshop',
        ])->assertHasNoFormErrors();

        $client->update(['assigned_to' => $colleague->id]);
        $this->actingAs($colleague);
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()
            ->assertSee(['Metal sheet cutting', 'Mr. Yen', 'The Accounts Manager', 'See the workshop', 'Meeting in Person', $this->user->name])
            ->assertSeeInOrder(['Inventory calculation', 'Management system'])
            ->assertDontSee(['Add task', 'Requirements']);
        Livewire::test(FollowUps::class)->assertCanSeeTableRecords([$client->activities()->planned()->sole()]);
    }

    public function test_contact_details_stay_the_same_on_the_business_and_its_primary_contact(): void
    {
        $lead = Lead::factory()->create(['name' => 'Karim', 'phone' => '01711111111']);
        $first = $lead->primaryContact;
        $this->assertSame(['Karim', '+8801711111111'], [$first->name, $first->phone]);

        $lead->update(['whatsapp' => '01822222222']);
        $this->assertSame('+8801822222222', $first->refresh()->whatsapp);

        $this->tab(ContactsRelationManager::class, $lead)
            ->callAction(TestAction::make('edit')->table($first), data: ['phone' => '01733333333'])
            ->assertHasNoFormErrors();
        $this->assertSame('+8801733333333', $lead->refresh()->phone);

        // Making someone else primary changes the business but not the first contact.
        $second = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'name' => 'Rahim', 'phone' => '01744444444']);
        $this->assertTrue($lead->refresh()->primaryContact->is($first));
        $this->tab(ContactsRelationManager::class, $lead)->callAction(TestAction::make('makePrimary')->table($second));

        $this->assertSame(['Rahim', '+8801744444444', null], [$lead->refresh()->name, $lead->phone, $lead->whatsapp]);
        $this->assertSame('Karim', $first->refresh()->name);
        $this->assertSame(2, $lead->contacts()->count());
    }

    public function test_more_contacts_can_be_added_to_a_lead_that_has_only_one(): void
    {
        $lead = Lead::factory()->create(['name' => 'Karim', 'phone' => '01711111111']);
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()->assertSeeLivewire(ContactsRelationManager::class);

        foreach ([['Rahim', 'Accounts Manager', '01722222222'], ['Selim', 'Store Keeper', '01733333333']] as [$name, $designation, $phone]) {
            $this->tab(ContactsRelationManager::class, $lead)
                ->callAction(TestAction::make('create')->table(), data: ['name' => $name, 'designation' => $designation, 'phone' => $phone, 'notes' => 'Call after 5 PM'])
                ->assertHasNoFormErrors()
                ->assertSee([$name, $designation, $phone, 'Call after 5 PM']);
        }

        $this->assertSame('Karim', $lead->refresh()->name);
        $this->get(LeadResource::getUrl('call', ['record' => $lead]))->assertOk()
            ->assertSeeInOrder(['Karim – +8801711111111', 'Rahim (Accounts Manager) – +8801722222222', 'Selim (Store Keeper) – +8801733333333']);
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

    public function test_an_inactive_contact_keeps_its_interactions(): void
    {
        $client = Client::factory()->create();
        $manager = Contact::factory()->create(['client_id' => $client->id, 'name' => 'Former Manager']);
        $client->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked about stock'], [$manager->id]);

        $this->tab(ContactsRelationManager::class, $client)
            ->assertActionDisabled(TestAction::make('deactivate')->table($client->primaryContact))
            ->callAction(TestAction::make('deactivate')->table($manager));

        $this->assertFalse($manager->refresh()->is_active);
        $this->tab(ContactsRelationManager::class, $client)->assertSee('Inactive');
        $this->tab(InteractionsRelationManager::class, $client)->assertSee('Former Manager');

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
        $client->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked'], [$used->id]);

        $this->assertFalse(auth()->user()->can('delete', $client->primaryContact));
        $this->assertFalse(auth()->user()->can('delete', $used));
        $this->assertTrue(auth()->user()->can('delete', $unused));
        $this->assertFalse($this->user->can('delete', $unused));
    }

    public function test_an_interaction_can_be_added_from_the_history(): void
    {
        foreach ([Lead::factory()->create(), Client::factory()->create()] as $business) {
            $this->tab(InteractionsRelationManager::class, $business)
                ->callAction(TestAction::make('addInteraction')->table(), data: ['subject' => 'Demo', 'description' => 'Asked for a demo'])
                ->assertHasNoFormErrors()
                ->assertDispatched('profile-updated')
                ->assertSee('Asked for a demo');

            $this->assertSame('Demo', $business->communications()->sole()->subject);
        }
    }

    public function test_contacts_of_another_business_cannot_be_added_to_an_interaction(): void
    {
        $stranger = Client::factory()->create()->primaryContact;

        $interaction = Client::factory()->create()->recordInteraction(['type' => ActivityType::Call, 'description' => 'Hello'], [$stranger->id]);

        $this->assertSame(0, $interaction->contacts()->count());
    }

    public function test_attachments_of_older_interactions_open_for_people_who_can_open_the_client(): void
    {
        $client = Client::factory()->create();
        $interaction = $client->recordInteraction(['type' => ActivityType::Call, 'description' => 'Sent the sheet']);
        Storage::disk(Document::DISK)->put('clients/stock.jpg', 'x');
        $file = $interaction->attachments()->create([
            'client_id' => $client->id, 'category' => 'client_file', 'title' => 'Stock', 'file_path' => 'clients/stock.jpg', 'file_name' => 'stock.jpg',
        ]);

        $this->get($file->viewUrl())->assertOk();
        $this->actingAs($this->employee(['clients'], ['view', 'edit']))->get($file->viewUrl())->assertForbidden();
    }

    public function test_records_follow_the_permissions_on_their_client(): void
    {
        $client = Client::factory()->create();
        $records = [
            $client->primaryContact,
            Task::factory()->create(['client_id' => $client->id]),
            Requirement::factory()->create(['client_id' => $client->id]),
            $client->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked']),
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
        $this->tab(ContactsRelationManager::class, $client)->assertOk()->assertActionHidden(TestAction::make('create')->table());
    }

    public function test_an_employee_finds_a_business_by_any_of_its_contacts(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Karim Traders']);
        Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'name' => 'Shafiq Accounts']);

        $this->assertCount(1, LeadResource::getGlobalSearchResults('Shafiq'));
        $this->actingAs($this->employee(['leads'], ['view']));
        $this->assertCount(0, LeadResource::getGlobalSearchResults('Shafiq'));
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
        $this->assertSame('+8801822222222', $client->primaryContact->whatsapp);
        $this->assertSame([$client->id, $client->id], [$task->refresh()->client_id, $requirement->refresh()->client_id]);
        $this->assertSame($client->id, Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id])->client_id);
    }

    public function test_converting_into_an_existing_client_does_not_list_the_same_person_twice(): void
    {
        $client = Client::factory()->create(['contact_person' => 'Karim', 'phone' => '+880 1711-222333']);
        $lead = Lead::factory()->create(['name' => 'karim', 'phone' => '01711222333']);
        $manager = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'phone' => '01799999999']);
        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked'], [$lead->primary_contact_id]);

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
        $used[0]->recordInteraction(['type' => ActivityType::Call, 'description' => 'Talked']);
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
        $lead->recordInteraction(['type' => ActivityType::Call, 'description' => 'Agreed on the price']);
        $project = LeadConverter::convert($lead, ['company_name' => 'Karim Traders', 'project_name' => 'POS']);
        $client = $project->client;

        $project->delete();

        $this->assertSame(0, Project::count());
        $this->assertSame('Agreed on the price', $client->communications()->sole()->description);
    }

    public function test_more_contacts_do_not_need_more_queries(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $lead = Lead::factory()->create();
        $queries = function () use ($lead): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->tab(ContactsRelationManager::class, $lead->fresh())->assertOk();

            return count(DB::getQueryLog());
        };
        Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id]);
        $queries();
        $withTwo = $queries();

        Contact::factory()->count(5)->create(['client_id' => null, 'lead_id' => $lead->id]);

        $this->assertSame($withTwo, $queries());
    }

    public function test_the_account_of_a_client_leaves_out_what_cancelled_projects_are_worth(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $client = Client::factory()->create();
        foreach ([[ProjectStatus::InProgress, 70000, 20000], [ProjectStatus::Completed, 30000, 30000], [ProjectStatus::Cancelled, 90000, 5000]] as [$status, $value, $received]) {
            Project::factory()->create(['client_id' => $client->id, 'status' => $status, 'total_value' => $value])
                ->forceFill(['amount_received' => $received])->save();
        }

        Livewire::test(ViewClient::class, ['record' => $client->id])
            ->assertSeeInOrder(['Projects', '3', 'Active', '1', 'Total project value', taka(100000), 'Received', taka(55000), 'Outstanding', taka(50000)]);
        Livewire::test(ViewClient::class, ['record' => Client::factory()->create()->id])
            ->assertSeeInOrder(['Total project value', taka(0), 'Received', taka(0), 'Outstanding', taka(0)]);
    }

    public function test_the_latest_meetings_on_a_profile_are_loaded_once(): void
    {
        $lead = Lead::factory()->create(['assigned_to' => $this->user->id]);
        $client = Client::factory()->create(['assigned_to' => $this->user->id]);
        foreach ([$lead, $client] as $business) {
            foreach (['First talk', 'Second talk', 'Third talk'] as $subject) {
                $business->recordInteraction(['type' => ActivityType::Call, 'subject' => $subject, 'description' => 'Talked'], [$business->primary_contact_id]);
            }
        }

        foreach ([LeadResource::getUrl('view', ['record' => $lead]), ClientResource::getUrl('view', ['record' => $client])] as $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->get($url)->assertOk()->assertSee('Third talk');

            $this->assertCount(1, array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "activities"') && str_ends_with($query['query'], 'limit 3')));
        }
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
