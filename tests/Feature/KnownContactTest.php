<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Shared\ContactsRelationManager;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Services\KnownContacts;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class KnownContactTest extends TestCase
{
    use RefreshDatabase;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        $this->colleague = User::factory()->create(['name' => 'Nadia Colleague']);
        $this->actingAs(User::factory()->withPermissions(['leads' => ['view', 'create', 'edit']])->create());
    }

    /** @param  array<string, mixed>  $data */
    private function type(array $data): Testable
    {
        return Livewire::test(ListLeads::class)->mountAction('create')->fillForm($data);
    }

    public function test_a_known_number_shows_enough_to_recognise_the_lead_and_nothing_confidential(): void
    {
        $lead = Lead::factory()->create([
            'business_name' => '<b>Karim</b> Traders', 'name' => 'Abdul Karim', 'business_type' => 'Wholesale shop', 'phone' => '+880 1711-111111',
            'assigned_to' => $this->colleague->id, 'email' => 'secret@example.com', 'budget' => 'Secret budget', 'notes' => 'Secret notes',
            'business_overview' => 'Secret overview',
        ]);

        $form = $this->type(['name' => 'Karim', 'phone' => '01711111111'])
            ->assertMountedActionModalSee(['This phone number or email is already in the system', '<b>Karim</b> Traders', 'Abdul Karim', 'Wholesale shop', 'Nadia Colleague'])
            ->assertMountedActionModalDontSee(['secret@example.com', 'Secret budget', 'Secret notes', 'Secret overview', LeadResource::getUrl('view', ['record' => $lead])]);

        $form->callMountedAction()->assertHasFormErrors(['number_checked']);
        $this->assertSame(1, Lead::count());

        $form->fillForm(['number_checked' => true])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(2, Lead::count());
    }

    public function test_an_admin_gets_no_link_either(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Karim Traders', 'whatsapp' => '01711111111']);
        $this->actingAs(User::factory()->admin()->create());

        $this->type(['name' => 'Karim', 'phone' => '8801711111111'])
            ->assertMountedActionModalSee('Karim Traders')
            ->assertMountedActionModalDontSee(LeadResource::getUrl('view', ['record' => $lead]));
    }

    public function test_an_unassigned_lead_and_a_client_are_found_too(): void
    {
        Lead::factory()->create(['phone' => '01711111111', 'assigned_to' => null])->forceFill(['assigned_to' => null])->saveQuietly();
        Client::factory()->create(['phone' => '01722222222', 'assigned_to' => $this->colleague->id]);

        $this->type(['phone' => '01711111111', 'whatsapp' => '01722222222'])
            ->assertMountedActionModalSee(['(lead)', 'Assigned to: Nobody yet', '(client)', 'Assigned to: Nadia Colleague']);
    }

    public function test_another_number_removes_the_warning_and_the_tick(): void
    {
        Lead::factory()->create(['phone' => '01711111111']);

        $this->type(['name' => 'Karim', 'phone' => '01711111111'])
            ->fillForm(['number_checked' => true])
            ->fillForm(['phone' => '01733333333'])
            ->assertMountedActionModalDontSee('This phone number or email is already in the system')
            ->fillForm(['phone' => '01711111111'])
            ->callMountedAction()
            ->assertHasFormErrors(['number_checked']);
    }

    public function test_an_existing_lead_is_only_checked_when_its_number_changes(): void
    {
        Lead::factory()->create(['phone' => '01711111111']);
        Lead::factory()->create(['phone' => '01722222222']);
        $lead = Lead::factory()->create(['phone' => '01711111111', 'assigned_to' => auth()->id()]);
        $contact = TestAction::make('editContact')->schemaComponent('contact', 'infolist');

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm(['budget' => '50,000'])->call('save')->assertHasNoFormErrors();
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction($contact, data: ['phone' => '01722222222'])->assertHasFormErrors(['number_checked']);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction($contact, data: ['phone' => '+8801711111111'])->assertHasNoFormErrors();
    }

    public function test_a_converted_lead_and_its_client_are_one_business(): void
    {
        $client = Client::factory()->create(['phone' => '01711111111']);
        $lead = Lead::factory()->create(['phone' => '01711111111']);
        $lead->forceFill(['client_id' => $client->id])->save();

        $this->assertSame([$lead->id], KnownContacts::owners(['phone' => '01711111111'])->map->id->all());
        $this->assertTrue(KnownContacts::owners(['phone' => '01711111111'])->first()->is($lead));
        $this->assertCount(0, KnownContacts::owners(['phone' => '123', 'email' => null]));
    }

    public function test_an_email_is_checked_in_any_case(): void
    {
        Lead::factory()->create(['business_name' => 'London Imports', 'email' => 'Info@London.example', 'country' => 'GB']);

        $this->type(['name' => 'John', 'email' => 'info@london.example'])
            ->assertMountedActionModalSee(['London Imports', 'United Kingdom'])
            ->callMountedAction()->assertHasFormErrors(['number_checked']);
    }

    public function test_a_contact_person_is_checked_against_other_businesses_only(): void
    {
        Lead::factory()->create(['business_name' => 'Other Traders', 'phone' => '01722222222', 'assigned_to' => $this->colleague->id]);
        $lead = Lead::factory()->create(['phone' => '01711111111', 'assigned_to' => auth()->id()]);
        $contacts = fn () => Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);
        $add = TestAction::make('create')->table();

        $contacts()->mountAction($add)->fillForm(['name' => 'Rahim', 'phone' => '01722 222222'])
            ->assertMountedActionModalSee('Other Traders')
            ->callMountedAction()->assertHasFormErrors(['number_checked'])
            ->fillForm(['number_checked' => true])->callMountedAction()->assertHasNoFormErrors();
        // The shop number of their own business is no duplicate.
        $contacts()->callAction($add, data: ['name' => 'Selim', 'phone' => '01711111111'])->assertHasNoFormErrors();
        $this->assertSame(['+8801711111111', '+8801722222222', '+8801711111111'], $lead->contacts()->oldest('id')->pluck('phone')->all());

        // Editing someone does not ask again about the number that was already saved.
        $contacts()->callAction(TestAction::make('edit')->table(Contact::firstWhere('name', 'Rahim')), data: ['designation' => 'Owner'])->assertHasNoFormErrors();
    }

    public function test_a_client_is_checked_when_it_is_added_and_edited(): void
    {
        $this->actingAs(User::factory()->withPermissions(['clients' => ['view', 'create', 'edit']])->create());
        Lead::factory()->create(['business_name' => 'Karim Traders', 'phone' => '01711111111', 'assigned_to' => $this->colleague->id]);

        Livewire::test(CreateClient::class)
            ->fillForm(['company_name' => 'Karim Ltd', 'phone' => '01711111111'])->assertSee('Karim Traders')
            ->call('create')->assertHasFormErrors(['number_checked'])
            ->fillForm(['number_checked' => true])->call('create')->assertHasNoFormErrors();

        $client = Client::sole();
        $this->assertSame(['+8801711111111', 'BD'], [$client->phone, $client->country]);
        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->assertDontSee('is already in the system')
            ->fillForm(['notes' => 'Pays on time'])->call('save')->assertHasNoFormErrors();
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()->assertSee('Bangladesh');
    }

    public function test_the_country_follows_the_number_and_filters_the_list(): void
    {
        $this->type(['name' => 'John', 'phone' => '+44 (0)7911 123456'])->assertSchemaStateSet(['country' => 'GB'])
            ->callMountedAction()->assertHasNoFormErrors();
        $this->type(['name' => 'Ali', 'country' => 'AE', 'phone' => '050 123 4567'])
            ->assertMountedActionModalSee('Saved as +971501234567 (United Arab Emirates)')->callMountedAction()->assertHasNoFormErrors();
        $this->type(['name' => 'Karim', 'phone' => '88 01711-111111'])->callMountedAction()->assertHasNoFormErrors();
        $this->type(['name' => 'Wrong', 'phone' => '971501234567'])->callMountedAction()->assertHasFormErrors(['phone']);

        $this->assertSame([['+447911123456', 'GB'], ['+971501234567', 'AE'], ['+8801711111111', 'BD']], Lead::oldest('id')->get()->map(fn (Lead $lead) => [$lead->phone, $lead->country])->all());
        [$john, $ali, $karim] = Lead::oldest('id')->get()->all();

        Livewire::test(ListLeads::class)->filterTable('country', ['GB', 'AE'])
            ->assertCanSeeTableRecords([$john, $ali])->assertCanNotSeeTableRecords([$karim]);
        Livewire::test(ListLeads::class)->searchTable('01711-111 111')
            ->assertCanSeeTableRecords([$karim])->assertCanNotSeeTableRecords([$john, $ali]);
        $this->assertCount(1, LeadResource::getGlobalSearchResults('07911 123456'));
    }

    public function test_the_migration_cleans_saved_numbers_and_keeps_what_it_cannot_read(): void
    {
        $lead = Lead::factory()->create();
        $odd = Lead::factory()->create();
        $migration = require database_path('migrations/2026_12_31_200000_add_country_and_clean_phone_numbers.php');
        $migration->down();
        DB::table('leads')->where('id', $lead->id)->update(['phone' => '01615-111111', 'whatsapp' => '8801615111111', 'updated_at' => '2026-01-01 00:00:00']);
        DB::table('leads')->where('id', $odd->id)->update(['phone' => 'ask Karim', 'whatsapp' => null]);
        DB::table('contacts')->where('id', $lead->primary_contact_id)->update(['phone' => '+880 1615-111111']);

        $migration->up();

        $this->assertSame(['+8801615111111', '+8801615111111', 'BD', '2026-01-01 00:00:00'], [$lead->refresh()->phone, $lead->whatsapp, $lead->country, $lead->updated_at->toDateTimeString()]);
        $this->assertSame('+8801615111111', $lead->primaryContact->phone);
        $this->assertSame(['ask Karim', null], [$odd->refresh()->phone, $odd->country]);
    }

    public function test_a_contact_person_can_be_from_another_country_than_the_business(): void
    {
        $lead = Lead::factory()->create(['phone' => '+447911123456', 'assigned_to' => auth()->id()]);
        $contacts = fn () => Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);
        $add = TestAction::make('create')->table();
        $this->assertSame('GB', $lead->primaryContact->country);

        // The box starts with the country of the business.
        $contacts()->callAction($add, data: ['name' => 'John', 'phone' => '07911 222333'])->assertHasNoFormErrors();
        $contacts()->callAction($add, data: ['name' => 'Karim', 'country' => 'BD', 'phone' => '01711-111111'])->assertHasNoFormErrors();
        $contacts()->mountAction($add)->fillForm(['name' => 'Ali', 'phone' => '+971 50 123 4567'])->assertSchemaStateSet(['country' => 'AE'])
            ->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame([['+447911222333', 'GB'], ['+8801711111111', 'BD'], ['+971501234567', 'AE']], $lead->contacts()->oldest('id')->skip(1)->take(3)->get()->map(fn (Contact $contact) => [$contact->phone, $contact->country])->all());

        // Making Karim the primary contact does not move the business to Bangladesh.
        $lead->refresh()->setPrimaryContact(Contact::firstWhere('name', 'Karim'));
        $this->assertSame(['+8801711111111', 'GB'], [$lead->refresh()->phone, $lead->country]);

        // A number changed on the lead changes the country of its primary contact.
        $lead->update(['phone' => '+14155552671', 'country' => 'US']);
        $this->assertSame('US', $lead->primaryContact()->value('country'));
    }

    public function test_the_migration_gives_contacts_a_country(): void
    {
        $lead = Lead::factory()->create(['phone' => '+447911123456', 'email' => 'a@example.com']);
        $noNumber = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'phone' => null]);
        $foreign = Contact::factory()->create(['client_id' => null, 'lead_id' => $lead->id, 'phone' => '+971501234567']);
        $migration = require database_path('migrations/2026_12_31_210000_add_country_to_contacts.php');

        $migration->down();
        $migration->up();

        $this->assertSame(['GB', 'GB', 'AE'], [$lead->primaryContact()->value('country'), $noNumber->refresh()->country, $foreign->refresh()->country]);
    }
}
