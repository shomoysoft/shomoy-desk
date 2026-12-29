<?php

namespace Database\Seeders;

use App\Enums\ActivityType;
use App\Enums\LeadSource;
use App\Enums\PaymentMethod;
use App\Enums\ProjectStatus;
use App\Enums\ProposalStatus;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\Proposal;
use Illuminate\Database\Seeder;

/**
 * Sample data to explore the app: `php artisan db:seed --class=DemoSeeder`.
 * Reset to a clean database with `php artisan migrate:fresh --seed`.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $keya = Client::create([
            'company_name' => 'Keya Travels and Tours',
            'contact_person' => 'Mr. Rahman',
            'designation' => 'Proprietor',
            'phone' => '01700000000',
            'email' => 'info@keyatravels.example',
            'address' => 'Dhaka, Bangladesh',
        ]);

        $project = Project::create([
            'client_id' => $keya->id,
            'name' => 'Travel Agency Website & Management System',
            'type' => 'Management System',
            'status' => ProjectStatus::Lead,
            'start_date' => now()->subDays(6),
            'expected_delivery_date' => now()->addWeeks(4),
            'total_value' => 35000,
        ]);

        $proposal = Proposal::create([
            'project_id' => $project->id,
            'title' => 'Travel Agency Website & Management System',
            'package_name' => 'Starter Dynamic System',
            'issue_date' => now()->subDays(5),
            'valid_until' => now()->addDays(10),
            'timeline' => '3–5 weeks',
            'payment_terms' => '50% advance, 50% on delivery',
            'scope' => "• Responsive website with packages, Hajj/Umrah and contact pages\n• Admin panel for bookings and inquiries\n• Invoice and payment tracking",
            'items' => [
                ['description' => 'Website design & development', 'quantity' => 1, 'unit_price' => 20000],
                ['description' => 'Booking management system', 'quantity' => 1, 'unit_price' => 15000],
            ],
            'terms' => setting('proposal_terms'),
        ]);
        $proposal->update(['status' => ProposalStatus::Sent]);
        $proposal->update(['status' => ProposalStatus::Accepted]);

        $first = PaymentRequest::create([
            'project_id' => $project->id,
            'stage' => 'Project Commencement',
            'percentage' => 50,
            'amount' => 17500,
            'issue_date' => now()->subDays(3),
            'due_date' => now()->addDays(4),
        ]);

        Payment::create([
            'project_id' => $project->id,
            'payment_request_id' => $first->id,
            'amount' => 17500,
            'method' => PaymentMethod::BankTransfer,
            'reference' => 'TRX-889021',
            'paid_at' => now()->subDay(),
        ]);

        $project->refresh()->update(['status' => ProjectStatus::InProgress]);

        PaymentRequest::create([
            'project_id' => $project->id,
            'stage' => 'Final Delivery',
            'percentage' => 50,
            'amount' => 17500,
            'issue_date' => now(),
            'due_date' => now()->addWeeks(4),
        ]);

        $hasan = Lead::create([
            'name' => 'Mr. Hasan',
            'phone' => '01800000000',
            'source' => LeadSource::Facebook,
            'interest' => 'Inventory software',
        ]);
        $hasan->planFollowUp(today());

        $sultana = Lead::create([
            'name' => 'Ms. Sultana',
            'phone' => '01900000000',
            'source' => LeadSource::Referral,
            'interest' => 'AI Automation',
            'business_name' => 'Sultana Fashion',
            'business_type' => 'Clothing shop',
        ]);
        $sultana->logContact(
            ActivityType::Call,
            'Runs two clothing shops and writes every sale in a khata.',
            today()->addDays(2),
            clientNotes: 'Worried that the staff cannot use a computer.',
            nextAction: 'Send a demo video on WhatsApp',
        );
        $sultana->update([
            'business_overview' => 'Sells clothes from 2 shops with 5 staff.',
            'current_process' => 'Every sale is written in a khata.',
            'problems' => 'Stock does not match between shops, and dues are forgotten.',
            'solution_needed' => 'Simple shop software that works on a phone.',
            'required_features' => "• Stock per branch\n• Sales and due tracking\n• Daily sales report",
        ]);
        $sultana->requestDocuments(['Cash memo', 'Stock register']);
    }
}
