<?php

namespace Tests\Feature;

use App\Enums\DocumentCategory;
use App\Enums\PaymentMethod;
use App\Enums\PaymentRequestStatus;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Models\Document;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BillingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Document::DISK);
        Storage::fake('public');
    }

    public function test_records_get_sequential_yearly_numbers(): void
    {
        $year = now()->year;
        $first = Project::factory()->create();
        $second = Project::factory()->create();

        $this->assertSame("PRJ-{$year}-001", $first->code);
        $this->assertSame("PRJ-{$year}-002", $second->code);

        $request = PaymentRequest::create(['project_id' => $first->id, 'stage' => 'Advance', 'amount' => 100, 'issue_date' => today()]);
        $this->assertSame("SS-PI-{$year}-001", $request->number);
    }

    public function test_payments_update_project_totals_and_request_status(): void
    {
        $project = Project::factory()->create(['total_value' => 35000]);
        $request = PaymentRequest::create([
            'project_id' => $project->id, 'stage' => 'Project Commencement', 'percentage' => 50,
            'amount' => 17500, 'issue_date' => today(),
        ]);

        $partial = Payment::create([
            'project_id' => $project->id, 'payment_request_id' => $request->id,
            'amount' => 10000, 'method' => PaymentMethod::Bkash, 'paid_at' => today(),
        ]);

        $this->assertSame(PaymentRequestStatus::PartiallyPaid, $request->refresh()->status);
        $this->assertEquals(10000, $project->refresh()->amount_received);

        Payment::create([
            'project_id' => $project->id, 'payment_request_id' => $request->id,
            'amount' => 7500, 'method' => PaymentMethod::Cash, 'paid_at' => today(),
        ]);

        $this->assertSame(PaymentRequestStatus::Paid, $request->refresh()->status);
        $this->assertEquals(17500, $project->refresh()->amount_received);
        $this->assertEquals(17500, $project->outstanding());

        $partial->delete();

        $this->assertSame(PaymentRequestStatus::PartiallyPaid, $request->refresh()->status);
        $this->assertEquals(7500, $project->refresh()->amount_received);
    }

    public function test_overdue_requests_are_detected(): void
    {
        $project = Project::factory()->create();
        PaymentRequest::create(['project_id' => $project->id, 'stage' => 'Late', 'amount' => 5000, 'issue_date' => today()->subDays(20), 'due_date' => today()->subDays(3)]);
        PaymentRequest::create(['project_id' => $project->id, 'stage' => 'Future', 'amount' => 5000, 'issue_date' => today(), 'due_date' => today()->addDays(3)]);

        $this->assertSame(1, PaymentRequest::overdue()->count());
        $this->assertEquals(5000, $project->load('paymentRequests')->overdueAmount());
    }

    public function test_accepting_a_proposal_moves_the_project_forward(): void
    {
        $project = Project::factory()->create(['status' => ProjectStatus::Lead, 'total_value' => 0]);
        $proposal = Proposal::create([
            'project_id' => $project->id, 'title' => 'Website', 'issue_date' => today(), 'discount' => 1000,
            'items' => [['description' => 'Design', 'quantity' => 1, 'unit_price' => 20000], ['description' => 'Pages', 'quantity' => 3, 'unit_price' => 5000]],
        ]);

        $this->assertEquals(34000, $proposal->total);

        $proposal->update(['status' => ProposalStatus::Sent]);
        $this->assertSame(ProjectStatus::ProposalSent, $project->refresh()->status);

        $proposal->update(['status' => ProposalStatus::Accepted]);
        $project->refresh();
        $this->assertSame(ProjectStatus::Approved, $project->status);
        $this->assertEquals(34000, $project->total_value);
    }

    public function test_pdfs_are_generated_stored_and_regenerated_in_place(): void
    {
        $project = Project::factory()->create();
        $proposal = Proposal::create(['project_id' => $project->id, 'title' => 'Website', 'issue_date' => today(), 'items' => [['description' => 'Site', 'quantity' => 1, 'unit_price' => 35000]]]);
        $request = PaymentRequest::create(['project_id' => $project->id, 'stage' => 'Advance', 'amount' => 17500, 'issue_date' => today(), 'due_date' => today()->addWeek()]);
        $payment = Payment::create(['project_id' => $project->id, 'payment_request_id' => $request->id, 'amount' => 17500, 'method' => PaymentMethod::BankTransfer, 'reference' => 'TRX1', 'paid_at' => today()]);

        $documents = [
            DocumentGenerator::proposal($proposal),
            DocumentGenerator::paymentRequest($request),
            DocumentGenerator::receipt($payment),
        ];

        foreach ($documents as $document) {
            Storage::disk(Document::DISK)->assertExists($document->file_path);
            $this->assertStringStartsWith('%PDF', Storage::disk(Document::DISK)->get($document->file_path));
            $this->assertStringStartsWith($project->storageFolder().'/', $document->file_path);
        }

        $this->assertSame(DocumentCategory::Receipt, $documents[2]->category);
        $this->assertSame($payment->receipt_number.'.pdf', $documents[2]->file_name);

        // Regenerating updates the same document record instead of adding another.
        DocumentGenerator::receipt($payment->refresh());
        $this->assertSame(3, $project->documents()->count());
    }

    public function test_signature_is_printed_except_above_another_receivers_name(): void
    {
        $project = Project::factory()->create();
        $proposal = Proposal::create(['project_id' => $project->id, 'title' => 'Website', 'issue_date' => today(), 'items' => [['description' => 'Site', 'quantity' => 1, 'unit_price' => 35000]]]);
        $request = PaymentRequest::create(['project_id' => $project->id, 'stage' => 'Advance', 'amount' => 17500, 'issue_date' => today()]);
        $payment = fn (?User $receiver): Payment => Payment::create([
            'project_id' => $project->id, 'amount' => 100, 'method' => PaymentMethod::Cash,
            'paid_at' => today(), 'received_by' => $receiver?->id,
        ]);
        $signatoryReceipt = $payment(User::factory()->create(['name' => 'Company Owner']));
        $unassignedReceipt = $payment(null);
        $staffReceipt = $payment(User::factory()->create(['name' => 'Staff Member']));

        $imageCounts = fn (): array => array_map(
            fn (Document $document): int => substr_count(Storage::disk(Document::DISK)->get($document->file_path), '/Subtype /Image'),
            [
                'proposal' => DocumentGenerator::proposal($proposal->refresh()),
                'request' => DocumentGenerator::paymentRequest($request->refresh()),
                'signatory' => DocumentGenerator::receipt($signatoryReceipt->refresh()),
                'unassigned' => DocumentGenerator::receipt($unassignedReceipt->refresh()),
                'staff' => DocumentGenerator::receipt($staffReceipt->refresh()),
            ],
        );

        $unsigned = $imageCounts();

        $path = UploadedFile::fake()->image('signature.png', 600, 200)->store('settings', Document::DISK);
        Setting::put(['signature' => $path, 'signatory_name' => 'company owner ']);
        $signed = $imageCounts();

        foreach (['proposal', 'request', 'signatory', 'unassigned'] as $document) {
            $this->assertGreaterThan($unsigned[$document], $signed[$document], $document);
        }

        $this->assertSame($unsigned['staff'], $signed['staff']);
    }

    public function test_documents_are_only_served_to_signed_in_users(): void
    {
        $project = Project::factory()->create();
        Storage::disk(Document::DISK)->put('projects/x/file.txt', 'hello');
        $document = Document::create([
            'project_id' => $project->id, 'category' => DocumentCategory::Agreement, 'title' => 'Agreement',
            'file_path' => 'projects/x/file.txt', 'file_name' => 'agreement.txt',
        ]);

        $this->assertSame($project->client_id, $document->client_id);

        $this->get($document->downloadUrl())->assertRedirect(route('filament.admin.auth.login'));

        $this->actingAs(User::factory()->create())
            ->get($document->downloadUrl())
            ->assertOk()
            ->assertDownload('agreement.txt');

        $document->delete();
        Storage::disk(Document::DISK)->assertMissing('projects/x/file.txt');
    }

    public function test_project_timeline_records_key_events(): void
    {
        $project = Project::factory()->create(['status' => ProjectStatus::Approved]);
        $project->update(['status' => ProjectStatus::InProgress]);
        Payment::create(['project_id' => $project->id, 'amount' => 5000, 'method' => PaymentMethod::Nagad, 'paid_at' => today()]);

        $descriptions = $project->activities()->pluck('description');

        $this->assertTrue($descriptions->contains(fn ($d) => str_contains($d, 'created')));
        $this->assertTrue($descriptions->contains('Status changed from Approved to In Progress'));
        $this->assertTrue($descriptions->contains(fn ($d) => str_contains($d, '৳5,000 payment received via Nagad')));
    }
}
