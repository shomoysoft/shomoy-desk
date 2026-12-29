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
            self::Leads => 'Only leads assigned to the employee, with the call guide, communications, requirements and files. Edit is needed to add communications.',
            self::Clients => 'Only clients assigned to the employee, with contact details and timeline. Edit is needed to add timeline notes.',
            self::Projects => 'Status, schedule and timeline, without prices.',
            self::Proposals => 'Shows the prices in each proposal.',
            self::PaymentRequests => 'Shows the amount of each request.',
            self::Payments => 'Shows the amount of each payment.',
            self::Documents => 'All files of projects, and of the employee\'s own leads and clients. Proposal, payment request and receipt files also need access to their own section.',
            self::Finance => 'Project values, received and outstanding amounts, and the income figures on the dashboard.',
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
