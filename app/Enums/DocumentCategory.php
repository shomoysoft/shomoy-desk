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
}
