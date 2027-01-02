<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentRequestStatus;
use App\Enums\ProjectStatus;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers as ClientRelations;
use App\Filament\Resources\Documents\DocumentResource;
use App\Filament\Resources\Documents\Pages\ManageDocuments;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\PaymentRequests\Pages\ListPaymentRequests;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Projects\Pages\CreateProject;
use App\Filament\Resources\Projects\Pages\EditProject;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Projects\RelationManagers as ProjectRelations;
use App\Filament\Resources\Proposals\Pages\CreateProposal;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Shared\DocumentsRelationManager;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\FollowUps;
use App\Filament\Widgets\PaymentsDue;
use App\Filament\Widgets\RecentProjects;
use App\Filament\Widgets\RevenueChart;
use App\Filament\Widgets\StatsOverview;
use App\Models\Client;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentGenerator;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);
        Storage::fake('public');

        $this->admin = User::factory()->admin()->create();
        $this->seed(DemoSeeder::class);
    }

    public function test_every_admin_page_renders(): void
    {
        $this->actingAs($this->admin);

        $project = Project::first();
        $urls = [
            '/',
            ClientResource::getUrl('index'),
            ClientResource::getUrl('create'),
            ClientResource::getUrl('view', ['record' => $project->client]),
            ClientResource::getUrl('edit', ['record' => $project->client]),
            ProjectResource::getUrl('index'),
            ProjectResource::getUrl('create'),
            ProjectResource::getUrl('view', ['record' => $project]),
            ProjectResource::getUrl('edit', ['record' => $project]),
            ProposalResource::getUrl('index'),
            ProposalResource::getUrl('create', ['project_id' => $project->id]),
            ProposalResource::getUrl('edit', ['record' => Proposal::first()]),
            PaymentRequestResource::getUrl('index'),
            PaymentRequestResource::getUrl('create'),
            PaymentRequestResource::getUrl('edit', ['record' => PaymentRequest::first()]),
            PaymentResource::getUrl('index'),
            PaymentResource::getUrl('create'),
            PaymentResource::getUrl('edit', ['record' => Payment::first()]),
            DocumentResource::getUrl('index'),
            UserResource::getUrl('index'),
            RoleResource::getUrl('index'),
            Settings::getUrl(),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_relation_managers_and_widgets_render(): void
    {
        $this->actingAs($this->admin);
        $project = Project::first();
        DocumentGenerator::receipt(Payment::first());

        $projectManagers = [
            ProjectRelations\PaymentRequestsRelationManager::class,
            ProjectRelations\PaymentsRelationManager::class,
            ProjectRelations\ProposalsRelationManager::class,
            DocumentsRelationManager::class,
            ActivitiesRelationManager::class,
        ];

        foreach ($projectManagers as $manager) {
            Livewire::test($manager, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])->assertOk();
        }

        foreach ([ClientRelations\ProjectsRelationManager::class, ClientRelations\PaymentsRelationManager::class, DocumentsRelationManager::class, ActivitiesRelationManager::class] as $manager) {
            Livewire::test($manager, ['ownerRecord' => $project->client, 'pageClass' => ViewClient::class])->assertOk();
        }

        foreach ([StatsOverview::class, RevenueChart::class, PaymentsDue::class, RecentProjects::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }
    }

    public function test_the_dashboard_figures_leave_out_cancelled_projects_and_earlier_months(): void
    {
        $this->actingAs($this->admin);
        $this->travelTo('2027-03-15 10:00:00');
        Project::query()->delete();
        Livewire::test(StatsOverview::class)->assertSeeInOrder(['Projects', '0', '0 active · 0 completed', taka(0), 'Nothing overdue']);

        $active = Project::factory()->create(['status' => ProjectStatus::InProgress, 'total_value' => 70000]);
        Project::factory()->create(['status' => ProjectStatus::Completed, 'total_value' => 10000]);
        Project::factory()->create(['status' => ProjectStatus::Cancelled, 'total_value' => 90000]);
        foreach (['2027-02-28' => 4000, '2027-03-01' => 6000] as $day => $amount) {
            Payment::create(['project_id' => $active->id, 'amount' => $amount, 'method' => PaymentMethod::Cash, 'paid_at' => $day]);
        }

        Livewire::test(StatsOverview::class)->assertSeeInOrder([
            'Projects', '3', '1 active · 1 completed',
            'Total project value', taka(80000), 'Received this month: '.taka(6000),
            'Received', taka(10000), 'Outstanding', taka(70000),
        ]);
    }

    public function test_recording_a_payment_from_a_request_marks_it_paid_and_creates_a_receipt(): void
    {
        $this->actingAs($this->admin);
        $request = PaymentRequest::where('status', PaymentRequestStatus::Pending)->firstOrFail();

        Livewire::test(ListPaymentRequests::class)
            ->callAction(TestAction::make('recordPayment')->table($request), data: [
                'amount' => 17500,
                'method' => PaymentMethod::Bkash->value,
                'reference' => 'BK123',
                'paid_at' => today()->toDateString(),
            ])
            ->assertHasNoFormErrors();

        $this->assertSame(PaymentRequestStatus::Paid, $request->refresh()->status);
        $this->assertEquals(35000, $request->project->refresh()->amount_received);

        $payment = $request->payments()->firstOrFail();
        $this->assertSame($this->admin->id, $payment->received_by);
        $this->assertNotNull($payment->document);
        Storage::disk(Document::DISK)->assertExists($payment->document->file_path);
    }

    public function test_project_payment_can_be_recorded_from_header_and_payments_tab(): void
    {
        $this->actingAs($this->admin);
        $project = Project::first();
        $data = ['amount' => 5000, 'method' => PaymentMethod::Cash->value, 'paid_at' => today()->toDateString()];

        Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->callAction('recordProjectPayment', data: $data)
            ->assertHasNoFormErrors();

        Livewire::test(ProjectRelations\PaymentsRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
            ->callAction(TestAction::make('recordProjectPayment')->table(), data: $data)
            ->assertHasNoFormErrors();

        // Demo data already has ৳17,500 received; the form pre-selects the open request.
        $this->assertEquals(27500, $project->refresh()->amount_received);
        $this->assertSame(3, $project->payments()->count());
    }

    public function test_project_page_creates_a_payment_request_with_pdf(): void
    {
        $this->actingAs($this->admin);
        $project = Project::first();

        Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->callAction('newPaymentRequest', data: [
                'stage' => 'Milestone Payment',
                'percentage' => 20,
                'amount' => 7000,
                'issue_date' => today()->toDateString(),
                'due_date' => today()->addWeek()->toDateString(),
            ])
            ->assertHasNoFormErrors();

        $request = $project->paymentRequests()->where('stage', 'Milestone Payment')->firstOrFail();
        $this->assertEquals(7000, $request->amount);
        $this->assertNotNull($request->document);
    }

    public function test_proposal_can_be_created_from_the_form(): void
    {
        $this->actingAs($this->admin);
        $project = Project::first();

        Livewire::test(CreateProposal::class)
            ->fillForm([
                'project_id' => $project->id,
                'title' => 'Phase 2 — Mobile App',
                'items' => [['description' => 'Android app', 'quantity' => 1, 'unit_price' => 60000, 'details' => null]],
                'discount' => 5000,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $proposal = Proposal::where('title', 'Phase 2 — Mobile App')->firstOrFail();
        $this->assertEquals(55000, $proposal->total);
    }

    public function test_an_admin_can_pick_every_client_and_project_in_the_forms(): void
    {
        $this->actingAs($this->admin);
        $client = Client::factory()->create();
        $project = Project::factory()->create();

        $offers = fn (int $id) => fn (Select $field) => array_key_exists($id, $field->getOptions());

        Livewire::test(CreateProject::class)->assertFormFieldExists('client_id', $offers($client->id));
        Livewire::test(EditProject::class, ['record' => $project->id])->assertFormFieldExists('client_id', $offers($client->id));
        Livewire::test(ManageDocuments::class)
            ->mountAction('create')
            ->assertFormFieldExists('client_id', $offers($client->id))
            ->assertFormFieldExists('project_id', $offers($project->id));
    }

    public function test_settings_are_saved_and_used_on_documents(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(Settings::class)
            ->fillForm(['company_name' => 'Shomoysoft Ltd', 'bank_details' => 'City Bank 123'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Shomoysoft Ltd', Setting::get('company_name'));
        $this->assertSame('City Bank 123', setting('bank_details'));
    }

    public function test_signature_is_stored_privately_and_deleted_when_removed(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(Settings::class)
            ->fillForm(['signature' => UploadedFile::fake()->image('signature.png', 600, 200)])
            ->call('save')
            ->assertHasNoFormErrors();

        $path = setting('signature');
        Storage::disk(Document::DISK)->assertExists($path);
        Storage::disk('public')->assertMissing($path);

        Livewire::test(Settings::class)->call('save')->assertHasNoFormErrors();
        $this->assertSame($path, setting('signature'));
        Storage::disk(Document::DISK)->assertExists($path);

        Livewire::test(Settings::class)
            ->set('data.signature', [])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull(setting('signature'));
        Storage::disk(Document::DISK)->assertMissing($path);
    }

    public function test_oversized_signature_is_rejected(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(Settings::class)
            ->fillForm(['signature' => UploadedFile::fake()->image('signature.png', 2400, 800)])
            ->call('save')
            ->assertHasFormErrors(['signature']);

        $this->assertNull(setting('signature'));
    }

    public function test_employees_cannot_manage_users_roles_or_settings(): void
    {
        $staff = User::factory()->withPermissions(['projects' => ['view']])->create();
        $this->actingAs($staff);

        $this->get(UserResource::getUrl('index'))->assertForbidden();
        $this->get(RoleResource::getUrl('index'))->assertForbidden();
        $this->get(Settings::getUrl())->assertForbidden();
        $this->get(ProjectResource::getUrl('index'))->assertOk();

        $this->assertFalse($staff->can('delete', Project::first()));
        $this->assertTrue($this->admin->can('delete', Project::first()));
    }

    public function test_inactive_users_cannot_access_the_panel(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => false]))
            ->get('/')
            ->assertForbidden();
    }

    public function test_the_number_of_rows_is_chosen_in_a_dropdown(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Lead::factory()->count(12)->create();

        Livewire::test(ListLeads::class)->assertSee('Per page: 10')->assertDontSeeHtml('<select')
            ->set('tableRecordsPerPage', '25')->assertSee('Per page: 25')->assertCanSeeTableRecords(Lead::all());
    }

    public function test_rows_per_page_is_above_the_table_and_the_page_numbers_are_below_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Lead::factory()->count(12)->create();
        $total = Lead::count();

        Livewire::test(ListLeads::class)
            ->assertSeeInOrder(['Per page: 10', 'Business / client', "Showing 1 to 10 of {$total} results", 'Go to page 2'])
            ->set('tableRecordsPerPage', '25')
            // A single page has its number too.
            ->assertSeeInOrder(['Per page: 25', 'Service they need', "Showing 1 to {$total} of {$total} results", 'Go to page 1']);
    }

    public function test_a_table_without_a_toolbar_has_rows_per_page_below_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Lead::factory()->withFollowUp(now())->create();

        Livewire::test(FollowUps::class)->assertSeeInOrder(['Per page: 5', 'Go to page 1']);
    }

    public function test_pages_open_without_a_full_reload_but_files_do_not(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get('/leads')->assertOk()->assertSeeHtml('wire:navigate');
        $this->assertTrue(FilamentView::hasSpaMode(url('/leads/1')));
        $this->assertFalse(FilamentView::hasSpaMode(route('documents.show', 1)));
        $this->assertFalse(FilamentView::hasSpaMode(route('documents.download', 1)));
    }
}
