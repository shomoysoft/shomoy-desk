<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DocumentCategory: string implements HasColor, HasLabel
{
    case Proposal = 'proposal';
    case PaymentRequest = 'payment_request';
    case Receipt = 'receipt';
    case Agreement = 'agreement';
    case CashMemo = 'cash_memo';
    case ClientReceipt = 'client_receipt';
    case Diary = 'diary';
    case Report = 'report';
    case Screenshot = 'screenshot';
    case BusinessForm = 'business_form';
    case ClientFile = 'client_file';
    case ProjectDocument = 'project_document';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Proposal => 'Proposal',
            self::PaymentRequest => 'Payment Request',
            self::Receipt => 'Receipt',
            self::Agreement => 'Agreement',
            self::CashMemo => 'Cash Memo',
            self::ClientReceipt => 'Payment Receipt',
            self::Diary => 'Handwritten Diary',
            self::Report => 'Report / Excel',
            self::Screenshot => 'Software Screenshot',
            self::BusinessForm => 'Business Form',
            self::ClientFile => 'Client File',
            self::ProjectDocument => 'Project Document',
            self::Other => 'Other',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Proposal => 'info',
            self::PaymentRequest => 'warning',
            self::Receipt => 'success',
            self::Agreement => 'primary',
            default => 'gray',
        };
    }

    /** The section whose access is needed to open these files, when it is not Documents. */
    public function section(): ?PermissionSection
    {
        return match ($this) {
            self::Proposal => PermissionSection::Proposals,
            self::PaymentRequest => PermissionSection::PaymentRequests,
            self::Receipt => PermissionSection::Payments,
            default => null,
        };
    }

    /** Papers a lead gives us, as options for a select. @return array<string, string> */
    public static function forLeads(): array
    {
        return collect([
            self::CashMemo, self::ClientReceipt, self::Diary, self::Report,
            self::Screenshot, self::BusinessForm, self::ClientFile, self::Other,
        ])->mapWithKeys(fn (self $category) => [$category->value => $category->getLabel()])->all();
    }
}
