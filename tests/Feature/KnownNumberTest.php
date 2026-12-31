<?php

namespace Tests\Feature;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\Lead;
use App\Models\User;
use App\Services\KnownNumbers;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class KnownNumberTest extends TestCase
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

    public function test_a_number_of_a_hidden_lead_says_whom_to_ask_without_showing_the_lead(): void
    {
        $lead = Lead::factory()->create(['business_name' => 'Secret Traders', 'phone' => '+880 1711-111111', 'assigned_to' => $this->colleague->id]);

        $form = $this->type(['name' => 'Karim', 'phone' => '01711111111'])
            ->assertMountedActionModalSee(['This number is already in the system', 'Nadia Colleague'])
            ->assertMountedActionModalDontSee(['Secret Traders', LeadResource::getUrl('view', ['record' => $lead])]);

        $form->callMountedAction()->assertHasFormErrors(['number_checked']);
        $this->assertSame(1, Lead::count());

        $form->fillForm(['number_checked' => true])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(2, Lead::count());
    }

    public function test_an_own_lead_is_named_with_a_link(): void
    {
        $lead = Lead::factory()->create(['business_name' => '<b>Karim</b> Traders', 'whatsapp' => '01711111111', 'assigned_to' => auth()->id()]);

        $this->type(['name' => 'Karim', 'phone' => '8801711111111'])
            ->assertMountedActionModalSee('<b>Karim</b> Traders')
            ->assertMountedActionModalSee(LeadResource::getUrl('view', ['record' => $lead]));
    }

    public function test_an_unassigned_lead_and_a_client_are_found_too(): void
    {
        Lead::factory()->create(['phone' => '01711111111', 'assigned_to' => null])->forceFill(['assigned_to' => null])->saveQuietly();
        Client::factory()->create(['phone' => '01722222222', 'assigned_to' => $this->colleague->id]);

        $this->type(['phone' => '01711111111', 'whatsapp' => '01722222222'])
            ->assertMountedActionModalSee(['A lead that is not assigned to anyone', 'A client assigned to Nadia Colleague']);
    }

    public function test_another_number_removes_the_warning_and_the_tick(): void
    {
        Lead::factory()->create(['phone' => '01711111111']);

        $this->type(['name' => 'Karim', 'phone' => '01711111111'])
            ->fillForm(['number_checked' => true])
            ->fillForm(['phone' => '01733333333'])
            ->assertMountedActionModalDontSee('This number is already in the system')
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

        $this->assertSame([$lead->id], KnownNumbers::owners(['01711111111'])->map->id->all());
        $this->assertTrue(KnownNumbers::owners(['01711111111'])->first()->is($lead));
        $this->assertCount(0, KnownNumbers::owners(['123', null]));
    }
}
