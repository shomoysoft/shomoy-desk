<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** A part of the app that a role can be given access to. */
enum PermissionSection: string implements HasLabel
{
    case Leads = 'leads';
    case Clients = 'clients';
    case Projects = 'projects';
    case Proposals = 'proposals';
    case PaymentRequests = 'payment_requests';
    case Payments = 'payments';
    case Documents = 'documents';
    case Finance = 'finance';

    public function getLabel(): string
    {
        return match ($this) {
            self::Leads => 'Leads',
            self::Clients => 'Clients',
            self::Projects => 'Projects',
            self::Proposals => 'Proposals & quotations',
            self::PaymentRequests => 'Payment requests',
            self::Payments => 'Payments & receipts',
            self::Documents => 'Documents',
            self::Finance => 'Money totals',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Leads => 'Only leads assigned to the employee, with the call guide, contacts, interactions, activities, requirements and files. Edit is needed to add any of these. Anyone can update an activity assigned to them.',
            self::Clients => 'Only clients assigned to the employee, with contacts, interactions, activities, requirements and timeline. Edit is needed to add any of these.',
            self::Projects => 'Only projects assigned to the employee or of their own clients: status, schedule and timeline, without prices.',
            self::Proposals => 'Only for projects the employee can see. Shows the prices in each proposal, and the client\'s contact details in the PDF.',
            self::PaymentRequests => 'Only for projects the employee can see. Shows the amount of each request, and the client\'s contact details in the PDF.',
            self::Payments => 'Only for projects the employee can see. Shows the amount of each payment, and the client\'s contact details in the receipt.',
            self::Documents => 'Only files of the employee\'s own leads and clients, and of projects they can see. Proposal, payment request and receipt files also need access to their own section.',
            self::Finance => 'Project values, received and outstanding amounts, and the income figures on the dashboard, all counted from the projects the employee can see.',
        };
    }

    /** @return array<string, string> */
    public function actions(): array
    {
        return $this === self::Finance
            ? ['view' => 'View']
            : ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'];
    }
}
