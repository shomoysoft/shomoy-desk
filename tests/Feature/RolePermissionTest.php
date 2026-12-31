<?php

namespace Tests\Feature;

use App\Enums\ActivityType;
use App\Enums\DocumentCategory;
use App\Enums\PermissionSection;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Filament\Pages\CallGuide;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Documents\DocumentResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\FilesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\ProposalsRelationManager;
use App\Filament\Resources\PaymentRequests\Pages\CreatePaymentRequest;
use App\Filament\Resources\PaymentRequests\Pages\ListPaymentRequests;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Payments\Pages\CreatePayment;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Projects\Pages\CreateProject;
use App\Filament\Resources\Projects\Pages\EditProject;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Resources\Projects\Pages\ViewProject;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Proposals\Pages\CreateProposal;
use App\Filament\Resources\Proposals\Pages\ListProposals;
use App\Filament\Resources\Proposals\ProposalResource;
use App\Filament\Resources\Roles\Pages\ManageRoles;
use App\Filament\Resources\Shared\ActivitiesRelationManager;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Widgets\FollowUps;
use App\Filament\Widgets\LeadStats;
use App\Filament\Widgets\PaymentsDue;
use App\Filament\Widgets\RecentProjects;
use App\Filament\Widgets\RevenueChart;
use App\Filament\Widgets\StatsOverview;
use App\Models\Activity;
use App\Models\Client;
use App\Models\Document;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentGenerator;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);
        $this->seed(DemoSeeder::class);
    }

    /** @param  array<string, array<int, string>>  $permissions */
    private function signInWith(array $permissions): User
    {
        $user = User::factory()->withPermissions($permissions)->create();
        $this->actingAs($user);

        return $user;
    }

    public function test_an_admin_creates_a_role_and_view_is_added_to_other_actions(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageRoles::class)
            ->callAction('create', data: ['name' => 'Sales', 'permissions' => ['leads' => ['edit'], 'clients' => ['view']]])
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['leads' => ['view', 'edit'], 'clients' => ['view']],
            Role::where('name', 'Sales')->sole()->permissions,
        );
    }

    public function test_a_role_can_be_changed_but_not_deleted_while_employees_have_it(): void
    {
        $employee = User::factory()->withPermissions(['leads' => ['view']])->create();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageRoles::class)
            ->assertActionDisabled(TestAction::make('delete')->table($employee->accessRole))
            ->callAction(TestAction::make('edit')->table($employee->accessRole), data: ['permissions' => ['leads' => [], 'projects' => ['view']]])
            ->assertHasNoFormErrors();

        $employee = $employee->fresh();
        $this->assertFalse($employee->can('viewAny', Lead::class));
        $this->assertTrue($employee->can('viewAny', Project::class));
    }

    public function test_an_employee_account_needs_a_role(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $data = ['name' => 'Rakib', 'email' => 'rakib@example.com', 'password' => 'secret-pass', 'role' => UserRole::Staff->value];

        Livewire::test(ManageUsers::class)
            ->callAction('create', data: $data)
            ->assertHasFormErrors(['role_id' => 'required']);

        $role = Role::factory()->create();
        Livewire::test(ManageUsers::class)
            ->callAction('create', data: [...$data, 'role_id' => $role->id])
            ->assertHasNoFormErrors();

        $this->assertTrue(User::where('email', 'rakib@example.com')->sole()->accessRole->is($role));
    }

    public function test_admins_cannot_lock_themselves_out(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        Livewire::test(ManageUsers::class)
            ->callAction(TestAction::make('edit')->table($admin), data: ['role' => UserRole::Staff->value, 'is_active' => false]);

        $this->assertTrue($admin->refresh()->isAdmin());
        $this->assertTrue($admin->is_active);
    }

    /** @return array<string, array{PermissionSection, class-string}> */
    public static function sections(): array
    {
        return [
            'leads' => [PermissionSection::Leads, LeadResource::class],
            'clients' => [PermissionSection::Clients, ClientResource::class],
            'projects' => [PermissionSection::Projects, ProjectResource::class],
            'proposals' => [PermissionSection::Proposals, ProposalResource::class],
            'payment requests' => [PermissionSection::PaymentRequests, PaymentRequestResource::class],
            'payments' => [PermissionSection::Payments, PaymentResource::class],
            'documents' => [PermissionSection::Documents, DocumentResource::class],
        ];
    }

    #[DataProvider('sections')]
    public function test_a_section_opens_only_with_its_own_permission(PermissionSection $section, string $resource): void
    {
        $this->signInWith([$section->value => ['view']]);
        $this->get($resource::getUrl('index'))->assertOk();
        $this->assertFalse($resource::canCreate());

        $others = collect(PermissionSection::cases())->reject(fn (PermissionSection $other) => $other === $section)
            ->mapWithKeys(fn (PermissionSection $other) => [$other->value => array_keys($other->actions())]);
        $this->signInWith($others->all());
        $this->get($resource::getUrl('index'))->assertForbidden();
    }

    public function test_an_employee_without_a_role_sees_nothing(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/')->assertOk()->assertDontSee('Leads')->assertDontSee('৳');
        $this->get(LeadResource::getUrl('index'))->assertForbidden();
        $this->get(CallGuide::getUrl())->assertForbidden();
    }

    public function test_the_default_role_works_with_leads_and_clients_without_seeing_money(): void
    {
        $role = Role::where('name', 'Client Communication')->sole();
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        $lead = Lead::first();
        $lead->update(['assigned_to' => auth()->id()]);
        $client = Client::first();
        $client->update(['assigned_to' => auth()->id()]);

        $this->get('/')->assertOk()->assertSee('Leads')->assertDontSee('৳');
        $this->get(CallGuide::getUrl())->assertOk();
        $this->get(LeadResource::getUrl('edit', ['record' => $lead]))->assertOk();
        $this->get(ClientResource::getUrl('index'))->assertOk()->assertSee($client->company_name)->assertDontSee('৳');
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertOk()
            ->assertDontSee('৳')->assertDontSee('Payment history');

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionVisible('call')
            ->assertActionHidden('convert')
            ->assertDontSee('Proposals');
    }

    public function test_widgets_follow_the_permissions(): void
    {
        $visible = fn () => collect([FollowUps::class, LeadStats::class, StatsOverview::class, RevenueChart::class, PaymentsDue::class, RecentProjects::class])
            ->filter(fn (string $widget) => $widget::canView())->values()->all();

        $this->signInWith(['leads' => ['view']]);
        $this->assertSame([FollowUps::class, LeadStats::class], $visible());

        $this->signInWith(['projects' => ['view'], 'payment_requests' => ['view']]);
        $this->assertSame([PaymentsDue::class, RecentProjects::class], $visible());

        $this->signInWith(['finance' => ['view']]);
        $this->assertSame([StatsOverview::class, RevenueChart::class], $visible());
        Livewire::test(StatsOverview::class)->assertOk()->assertSee('Outstanding');
    }

    public function test_view_only_access_hides_every_action_that_changes_something(): void
    {
        $this->signInWith(collect(PermissionSection::cases())->mapWithKeys(fn (PermissionSection $s) => [$s->value => ['view']])->all());
        $project = Project::first();
        $request = PaymentRequest::open()->first();
        $proposal = Proposal::first();
        Lead::first()->update(['assigned_to' => auth()->id()]);
        Client::query()->update(['assigned_to' => auth()->id()]);

        Livewire::test(ViewLead::class, ['record' => Lead::first()->getRouteKey()])
            ->assertActionHidden('call')
            ->assertActionHidden('planSchedule')
            ->assertActionHidden('convert')
            ->assertActionHidden('edit');

        Livewire::test(FilesRelationManager::class, ['ownerRecord' => Lead::first(), 'pageClass' => ViewLead::class])
            ->assertActionHidden(TestAction::make('uploadFiles')->table());

        Livewire::test(ViewProject::class, ['record' => $project->getRouteKey()])
            ->assertActionHidden('recordProjectPayment')
            ->assertActionHidden('newPaymentRequest')
            ->assertActionHidden('newProposal')
            ->assertActionHidden('changeStatus')
            ->assertActionHidden('edit');

        Livewire::test(ListPaymentRequests::class)
            ->assertActionHidden(TestAction::make('recordPayment')->table($request))
            ->assertActionHidden(TestAction::make('cancel')->table($request));

        Livewire::test(ListProposals::class)
            ->assertActionHidden(TestAction::make('markSent')->table($proposal))
            ->assertActionHidden(TestAction::make('replicate')->table($proposal));

        Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class])
            ->assertActionHidden(TestAction::make('create')->table());
    }

    public function test_project_amounts_are_hidden_and_kept_without_the_money_permission(): void
    {
        $this->signInWith(['projects' => ['view', 'edit']]);
        Client::query()->update(['assigned_to' => auth()->id()]);
        $project = Project::first();
        $project->update(['total_value' => 98765]);

        $this->get(ProjectResource::getUrl('index'))->assertOk()->assertDontSee('98,765')->assertDontSee('With outstanding');
        $this->get(ProjectResource::getUrl('view', ['record' => $project]))->assertOk()
            ->assertDontSee('98,765')->assertDontSee('৳');
        // The raw value must not be in the data sent to the browser either.
        $this->get(ProjectResource::getUrl('edit', ['record' => $project]))->assertOk()->assertDontSee('98765');

        Livewire::test(EditProject::class, ['record' => $project->getRouteKey()])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Renamed', $project->refresh()->name);
        $this->assertEquals(98765, $project->total_value);
    }

    public function test_the_timeline_leaves_out_amounts_the_user_may_not_see(): void
    {
        $project = Project::first();
        $project->update(['total_value' => 40000]);
        $project->activities()->create(['type' => 'call', 'description' => 'Talked about the logo']);
        $timeline = fn () => Livewire::test(ActivitiesRelationManager::class, ['ownerRecord' => $project, 'pageClass' => ViewProject::class]);

        $this->signInWith(['projects' => ['view']]);
        Client::query()->update(['assigned_to' => auth()->id()]);
        $timeline()->assertSee('Talked about the logo')->assertDontSee('৳');

        $this->signInWith(['projects' => ['view'], 'payments' => ['view']]);
        $timeline()->assertSee('payment received')->assertDontSee('Project value updated');
    }

    public function test_files_can_only_be_opened_with_access_to_their_section(): void
    {
        $receipt = DocumentGenerator::receipt(Payment::first());
        $lead = Lead::first();
        Storage::disk(Document::DISK)->put('leads/memo.jpg', 'x');
        $lead->attachFiles(['leads/memo.jpg' => 'memo.jpg']);
        $leadFile = $lead->documents()->sole();
        Storage::disk(Document::DISK)->put('x/agreement.txt', 'x');
        $agreement = Document::create([
            'project_id' => Project::first()->id, 'category' => DocumentCategory::Agreement, 'title' => 'Agreement',
            'file_path' => 'x/agreement.txt', 'file_name' => 'agreement.txt',
        ]);

        $this->signInWith(['leads' => ['view']]);
        $lead->update(['assigned_to' => auth()->id()]);
        $this->get($leadFile->viewUrl())->assertOk();
        $this->get($receipt->viewUrl())->assertForbidden();
        $this->get($receipt->downloadUrl())->assertForbidden();
        $this->get($agreement->viewUrl())->assertForbidden();

        $this->signInWith(['documents' => ['view']]);
        Client::query()->update(['assigned_to' => auth()->id()]);
        $this->get($agreement->viewUrl())->assertOk();
        $this->get($receipt->viewUrl())->assertForbidden();
        $this->get(DocumentResource::getUrl('index'))->assertOk()
            ->assertSee('agreement.txt')->assertDontSee($receipt->title);

        $this->signInWith(['payments' => ['view']]);
        Client::query()->update(['assigned_to' => auth()->id()]);
        $this->get($receipt->viewUrl())->assertOk();
        $this->get($leadFile->viewUrl())->assertForbidden();
    }

    public function test_employees_reach_only_the_leads_assigned_to_them(): void
    {
        [$other, $own] = Lead::orderBy('id')->get()->all();
        Activity::query()->planned()->delete();
        [$otherPlan, $ownPlan] = collect([$other, $own])->map(fn (Lead $lead) => $lead->planSchedule(ActivityType::Call, now()->addDay()))->all();
        Storage::disk(Document::DISK)->put('leads/memo.jpg', 'x');
        $other->attachFiles(['leads/memo.jpg' => 'others-memo.jpg']);
        $otherFile = $other->documents()->sole();
        $actions = ['view', 'create', 'edit', 'delete'];
        $user = $this->signInWith(['leads' => $actions, 'documents' => $actions]);
        $own->update(['assigned_to' => $user->id]);
        $other->update(['assigned_to' => User::factory()->create()->id]);

        Livewire::test(ListLeads::class)
            ->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other])
            ->assertActionHidden(TestAction::make('assign')->table()->bulk());
        Livewire::test(FollowUps::class)->assertCanSeeTableRecords([$ownPlan])->assertCanNotSeeTableRecords([$otherPlan]);
        Livewire::test(LeadStats::class)->assertSeeInOrder(['Total leads', '1', 'Not Contacted']);
        $this->assertFalse($user->can('update', $otherPlan));
        $this->assertSame([$own->label()], LeadResource::getGlobalSearchResults('0')->pluck('title')->all());

        $this->get(LeadResource::getUrl('view', ['record' => $own]))->assertOk();
        $this->get(LeadResource::getUrl('view', ['record' => $other]))->assertNotFound();
        $this->get(LeadResource::getUrl('edit', ['record' => $other]))->assertNotFound();
        $this->assertFalse($user->can('update', $other));
        $this->assertFalse($user->can('delete', $other));
        $this->assertFalse($user->can('delete', $other->activities()->first()));

        $this->get($otherFile->viewUrl())->assertForbidden();
        $this->get(DocumentResource::getUrl('index'))->assertOk()->assertDontSee('others-memo.jpg');
    }

    public function test_the_owner_shares_a_lead_and_the_colleague_cannot_pass_it_on(): void
    {
        $permissions = ['leads' => ['view', 'edit']];
        $owner = $this->signInWith($permissions);
        $lead = Lead::factory()->withFollowUp(now()->addDay())->create();
        $colleague = User::factory()->withPermissions($permissions)->create();
        $withoutLeads = User::factory()->withPermissions(['clients' => ['view']])->create();
        $view = fn () => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]);

        $view()->callAction('share', data: ['participant_ids' => [$withoutLeads->id]])->assertHasFormErrors();
        $view()->callAction('share', data: ['participant_ids' => [$colleague->id]])->assertHasNoFormErrors();
        $this->assertSame([$colleague->id], $lead->participants()->pluck('users.id')->all());

        $this->actingAs($colleague);
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()->assertSee($owner->name);
        Livewire::test(ListLeads::class)->assertCanSeeTableRecords([$lead])
            ->filterTable('mine')->assertCanNotSeeTableRecords([$lead]);
        $view()->assertActionVisible('call')->assertActionHidden('handOver')->assertActionHidden('share');
        $this->assertTrue($colleague->can('update', $lead->activities()->planned()->sole()));

        $this->actingAs($owner);
        $view()->callAction('share', data: ['participant_ids' => []])->assertHasNoFormErrors();
        $this->actingAs($colleague)->get(LeadResource::getUrl('view', ['record' => $lead]))->assertNotFound();
    }

    public function test_handing_over_a_lead_moves_access_and_leaves_a_note(): void
    {
        $permissions = ['leads' => ['view', 'edit']];
        $owner = $this->signInWith($permissions);
        $next = User::factory()->withPermissions($permissions)->create();
        $lead = Lead::factory()->create();
        $lead->participants()->attach($next);
        $handOver = fn (User $to, array $data) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('handOver', data: ['assigned_to' => $to->id, ...$data]);

        $handOver($next, ['note' => ''])->assertHasFormErrors(['note' => 'required']);
        $handOver($next, ['note' => 'Demo done, wants a price'])
            ->assertHasNoFormErrors()
            ->assertRedirect(LeadResource::getUrl('index'));

        $this->assertSame($next->id, $lead->refresh()->assigned_to);
        $note = $lead->communications()->sole();
        $this->assertSame(["Handed over from {$owner->name} to {$next->name}", 'Demo done, wants a price', $owner->id], [$note->subject, $note->description, $note->user_id]);
        $this->assertSame(0, $lead->participants()->count());
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertNotFound();

        $this->actingAs($next);
        $handOver($owner, ['note' => 'Back to you', 'keep_access' => true])->assertHasNoFormErrors()->assertNoRedirect();
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()->assertSee('Shared with');
    }

    public function test_employees_reach_only_the_clients_assigned_to_them(): void
    {
        $actions = ['view', 'create', 'edit', 'delete'];
        $other = Client::factory()->create(['company_name' => 'Others Ltd', 'phone' => '01555000111']);
        $file = fn (Client $client, string $name) => Document::create([
            'client_id' => $client->id, 'category' => DocumentCategory::Agreement, 'title' => $name, 'file_path' => "x/{$name}", 'file_name' => $name,
        ]);
        $user = $this->signInWith(['clients' => $actions, 'documents' => $actions, 'projects' => $actions]);
        $own = Client::factory()->create(['company_name' => 'Own Ltd']);
        [$ownFile, $otherFile] = [$file($own, 'own.txt'), $file($other, 'other.txt')];
        Storage::disk(Document::DISK)->put('x/own.txt', 'x');

        $this->assertSame($user->id, $own->assigned_to);
        Livewire::test(ListClients::class)
            ->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other])
            ->assertActionHidden(TestAction::make('assign')->table()->bulk());
        $this->assertSame(['Own Ltd'], ClientResource::getGlobalSearchResults('Ltd')->pluck('title')->all());
        $this->get(ClientResource::getUrl('view', ['record' => $own]))->assertOk();
        $this->get(ClientResource::getUrl('view', ['record' => $other]))->assertNotFound();
        $this->get(ClientResource::getUrl('edit', ['record' => $other]))->assertNotFound();
        $this->assertFalse($user->can('update', $other));
        $this->assertFalse($user->can('delete', $other));

        $this->get($ownFile->viewUrl())->assertOk();
        $this->get($otherFile->viewUrl())->assertForbidden();
        $this->get(DocumentResource::getUrl('index'))->assertOk()->assertSee('own.txt')->assertDontSee('other.txt');

        Livewire::test(CreateProject::class)
            ->fillForm(['client_id' => $other->id, 'name' => 'Sneaky'])->call('create')->assertHasFormErrors(['client_id']);
    }

    public function test_employees_reach_only_projects_and_billing_of_their_own_clients(): void
    {
        Client::query()->update(['assigned_to' => null]);
        $user = $this->signInWith(collect(PermissionSection::cases())->mapWithKeys(fn (PermissionSection $s) => [$s->value => array_keys($s->actions())])->all());
        $records = function (string $company, ?int $assignedTo): array {
            $client = Client::factory()->create(['company_name' => $company]);
            $client->update(['assigned_to' => $assignedTo]);
            $project = Project::factory()->create(['client_id' => $client->id, 'name' => "{$company} Website", 'status' => ProjectStatus::Approved, 'total_value' => 50000]);
            $request = PaymentRequest::create(['project_id' => $project->id, 'stage' => 'Advance Payment', 'amount' => 20000, 'issue_date' => today()->subDays(9), 'due_date' => today()->subDay()]);
            $payment = Payment::create(['project_id' => $project->id, 'amount' => 7000, 'method' => 'cash', 'paid_at' => today()]);
            $proposal = Proposal::create(['project_id' => $project->id, 'title' => "{$company} Offer", 'issue_date' => today(), 'items' => [['description' => 'Site', 'quantity' => 1, 'unit_price' => 50000]]]);

            return [$project, $request, $payment, $proposal, DocumentGenerator::receipt($payment)];
        };
        $own = $records('Own Ltd', $user->id);
        $other = $records('Others Ltd', User::factory()->create()->id);

        foreach ([ListProjects::class, ListPaymentRequests::class, ListPayments::class, ListProposals::class] as $i => $page) {
            Livewire::test($page)->assertCanSeeTableRecords([$own[$i]])->assertCanNotSeeTableRecords([$other[$i]]);
            foreach (['view', 'update', 'delete', 'replicate'] as $ability) {
                $this->assertTrue($user->can($ability, $own[$i]));
                $this->assertFalse($user->can($ability, $other[$i]));
            }
        }
        foreach ([ProjectResource::class, PaymentRequestResource::class, PaymentResource::class, ProposalResource::class] as $i => $resource) {
            $this->get($resource::getUrl('edit', ['record' => $own[$i]]))->assertOk();
            $this->get($resource::getUrl('edit', ['record' => $other[$i]]))->assertNotFound();
            $this->assertCount(1, $resource::getGlobalSearchResults('Ltd'));
        }
        $this->get(ProjectResource::getUrl('view', ['record' => $own[0]]))->assertOk();
        $this->get(ProjectResource::getUrl('view', ['record' => $other[0]]))->assertNotFound();

        // Files, badges and dashboard figures.
        $this->get($own[4]->viewUrl())->assertOk();
        $this->get($other[4]->viewUrl())->assertForbidden();
        $this->get(DocumentResource::getUrl('index'))->assertOk()->assertSee($own[4]->file_name)->assertDontSee($other[4]->file_name);
        $this->assertSame('1', ProjectResource::getNavigationBadge());
        $this->assertSame('1', PaymentRequestResource::getNavigationBadge());
        Livewire::test(RecentProjects::class)->assertCanSeeTableRecords([$own[0]])->assertCanNotSeeTableRecords([$other[0]]);
        Livewire::test(PaymentsDue::class)->assertCanSeeTableRecords([$own[1]])->assertCanNotSeeTableRecords([$other[1]]);
        Livewire::test(StatsOverview::class)->assertSeeInOrder(['Projects', '1', 'Total project value', taka(50000), 'Received', taka(7000), 'Outstanding', taka(43000)]);

        // Billing cannot be added to someone else's project, and a link to it reveals nothing.
        $this->get(ProposalResource::getUrl('create', ['project_id' => $own[0]->id]))->assertOk()->assertSee('Own Ltd Website');
        $this->get(ProposalResource::getUrl('create', ['project_id' => $other[0]->id]))->assertOk()->assertDontSee('Others Ltd');
        foreach ([CreateProposal::class, CreatePaymentRequest::class, CreatePayment::class] as $page) {
            Livewire::test($page)->assertOk()->fillForm(['project_id' => $other[0]->id])->call('create')->assertHasFormErrors(['project_id']);
        }
    }

    public function test_a_person_assigned_to_a_project_reaches_it_but_not_its_client(): void
    {
        $user = $this->signInWith(collect(PermissionSection::cases())->mapWithKeys(fn (PermissionSection $s) => [$s->value => array_keys($s->actions())])->all());
        $colleague = User::factory()->create();
        $client = Client::factory()->create(['company_name' => 'Others Ltd', 'contact_person' => 'Mr. Hidden', 'phone' => '01555000111']);
        $client->update(['assigned_to' => $colleague->id]);
        [$assigned, $other] = Project::factory()->count(2)->create(['client_id' => $client->id])->all();
        $assigned->update(['assigned_to' => $user->id]);
        $other->update(['assigned_to' => $colleague->id]);
        [$payment, $otherPayment] = collect([$assigned, $other])
            ->map(fn (Project $project) => Payment::create(['project_id' => $project->id, 'amount' => 7000, 'method' => 'cash', 'paid_at' => today()]))->all();
        [$receipt, $otherReceipt] = [DocumentGenerator::receipt($payment), DocumentGenerator::receipt($otherPayment)];

        Livewire::test(ListProjects::class)->assertCanSeeTableRecords([$assigned])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(ListPayments::class)->assertCanSeeTableRecords([$payment])->assertCanNotSeeTableRecords([$otherPayment]);
        $this->assertCount(1, ProjectResource::getGlobalSearchResults('Others Ltd'));
        $this->get($receipt->viewUrl())->assertOk();
        $this->get($otherReceipt->viewUrl())->assertForbidden();
        $this->get(ProjectResource::getUrl('view', ['record' => $other]))->assertNotFound();

        // The client itself, its contact details and its other projects stay closed.
        $this->get(ProjectResource::getUrl('view', ['record' => $assigned]))->assertOk()
            ->assertSee('Others Ltd')->assertDontSee('Mr. Hidden')->assertDontSee('01555000111');
        $this->get(ClientResource::getUrl('view', ['record' => $client]))->assertNotFound();

        // Editing keeps the client, and only an admin decides who is assigned.
        Livewire::test(EditProject::class, ['record' => $assigned->getRouteKey()])
            ->assertFormFieldHidden('assigned_to')
            ->fillForm(['name' => 'Renamed'])
            ->set('data.assigned_to', $colleague->id)
            ->call('save')
            ->assertHasNoFormErrors();
        $assigned->refresh();
        $this->assertSame(['Renamed', $client->id, $user->id], [$assigned->name, $assigned->client_id, $assigned->assigned_to]);

        $assigned->update(['assigned_to' => null]);
        $this->get(ProjectResource::getUrl('view', ['record' => $assigned]))->assertNotFound();
        $this->get($receipt->viewUrl())->assertForbidden();
    }

    public function test_an_admin_assigns_a_project(): void
    {
        $employee = User::factory()->withPermissions(['projects' => ['view']])->create();
        $project = Project::first();
        $this->assertFalse($employee->can('view', $project));
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(EditProject::class, ['record' => $project->getRouteKey()])
            ->fillForm(['assigned_to' => $employee->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($employee->can('view', $project->fresh()));
    }

    public function test_a_lead_does_not_open_the_project_of_someone_elses_client(): void
    {
        $user = $this->signInWith(['leads' => ['view', 'edit'], 'projects' => ['view'], 'proposals' => ['view', 'create']]);
        $lead = Lead::factory()->create();
        $client = Client::factory()->create();
        $client->update(['assigned_to' => User::factory()->create()->id]);
        $project = Project::factory()->create(['client_id' => $client->id]);
        $proposal = Proposal::create(['project_id' => $project->id, 'title' => 'Hidden Offer', 'issue_date' => today(), 'items' => []]);
        $lead->forceFill(['client_id' => $client->id, 'project_id' => $project->id])->save();
        $url = ProjectResource::getUrl('view', ['record' => $project]);
        $proposals = fn () => Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $lead->fresh(), 'pageClass' => ViewLead::class]);

        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()->assertDontSee($url);
        $proposals()->assertCanNotSeeTableRecords([$proposal])->assertActionHidden(TestAction::make('create')->table());

        $client->update(['assigned_to' => $user->id]);
        $this->get(LeadResource::getUrl('view', ['record' => $lead]))->assertOk()->assertSee($url);
        $proposals()->assertCanSeeTableRecords([$proposal])->assertActionVisible(TestAction::make('create')->table());
    }

    public function test_an_admin_hands_out_clients(): void
    {
        $employee = User::factory()->withPermissions(['clients' => ['view']])->create();
        $this->actingAs(User::factory()->admin()->create());
        $clients = Client::all();

        Livewire::test(ListClients::class)
            ->set('activeTab', 'unassigned')
            ->selectTableRecords($clients->modelKeys())
            ->callAction(TestAction::make('assign')->table()->bulk(), data: ['assigned_to' => $employee->id])
            ->assertHasNoFormErrors()
            ->assertCanNotSeeTableRecords($clients);

        $this->assertSame($clients->count(), Client::visibleTo($employee)->count());
    }

    public function test_converting_a_lead_respects_who_has_the_client(): void
    {
        $existing = Client::factory()->create(['phone' => '01555000111', 'assigned_to' => User::factory()->create()->id]);
        $user = $this->signInWith(['leads' => ['edit'], 'clients' => ['create'], 'projects' => ['create']]);
        $duplicate = Lead::factory()->create(['phone' => '01555000111']);
        $new = Lead::factory()->create(['phone' => '01555000222']);
        $clients = Client::count();
        $convert = fn (Lead $lead, array $data = []) => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('convert', data: ['project_name' => 'POS', ...$data]);

        $convert($duplicate)->assertNotified('We already have this client');
        $convert($duplicate, ['is_existing_client' => true, 'client_id' => $existing->id])->assertHasFormErrors(['client_id']);
        $this->assertFalse($duplicate->refresh()->isConverted());
        $this->assertSame($clients, Client::count());

        $convert($new)->assertHasNoFormErrors();
        $this->assertSame($user->id, $new->refresh()->client->assigned_to);
    }

    public function test_an_employee_keeps_the_leads_they_add_and_cannot_reassign_them(): void
    {
        $user = $this->signInWith(['leads' => ['view', 'create', 'edit']]);
        $colleague = User::factory()->create();

        Livewire::test(ListLeads::class)
            ->callAction('create', data: ['name' => 'Karim', 'phone' => '01711111111', 'assigned_to' => $colleague->id])
            ->assertHasNoFormErrors();
        $lead = Lead::where('name', 'Karim')->sole();
        $this->assertSame($user->id, $lead->assigned_to);

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertFormFieldHidden('assigned_to')
            ->set('data.assigned_to', $colleague->id)
            ->call('save');
        $this->assertSame($user->id, $lead->refresh()->assigned_to);
    }

    public function test_an_admin_sees_every_lead_and_hands_them_out(): void
    {
        $employee = User::factory()->withPermissions(['leads' => ['view']])->create();
        $this->actingAs(User::factory()->admin()->create());
        $leads = Lead::all();

        Livewire::test(ListLeads::class)
            ->set('activeTab', 'unassigned')
            ->assertCanSeeTableRecords($leads)
            ->selectTableRecords($leads->modelKeys())
            ->callAction(TestAction::make('assign')->table()->bulk(), data: ['assigned_to' => $employee->id])
            ->assertHasNoFormErrors()
            ->assertCanNotSeeTableRecords($leads)
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords($leads);

        $this->assertSame($leads->count(), Lead::visibleTo($employee)->count());
    }

    public function test_an_admin_has_a_tab_with_their_own_leads(): void
    {
        $this->actingAs($admin = User::factory()->admin()->create());
        $mine = Lead::factory()->create(['assigned_to' => $admin->id]);
        $theirs = Lead::factory()->create(['assigned_to' => User::factory()->create()->id]);
        $nobodys = Lead::factory()->create();

        Livewire::test(ListLeads::class)
            ->assertSee('My leads')
            ->set('activeTab', 'mine')
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs, $nobodys]);

        $this->signInWith(['leads' => ['view']]);
        Livewire::test(ListLeads::class)->assertDontSee('My leads');
    }

    public function test_a_deactivated_admin_cannot_open_files(): void
    {
        $receipt = DocumentGenerator::receipt(Payment::first());

        $this->actingAs(User::factory()->admin()->create(['is_active' => false]))
            ->get($receipt->viewUrl())
            ->assertForbidden();
    }

    public function test_the_documents_of_a_lead_refresh_with_only_access_to_leads(): void
    {
        $employee = User::factory()->withPermissions(['leads' => ['view', 'create', 'edit']])->create();
        $this->actingAs($employee);
        $lead = Lead::factory()->create(['assigned_to' => $employee->id]);
        $files = Livewire::test(FilesRelationManager::class, ['ownerRecord' => $lead, 'pageClass' => ViewLead::class]);

        // Sent to the whole lead page after something is saved.
        $files->dispatch('profile-updated')->assertOk();

        // Not any more once the lead belongs to someone else.
        $lead->update(['assigned_to' => User::factory()->create()->id]);
        $files->dispatch('profile-updated')->assertForbidden();
    }
}
