<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ProjectStatus: string implements HasColor, HasLabel
{
    case Lead = 'lead';
    case ProposalSent = 'proposal_sent';
    case Approved = 'approved';
    case PaymentPending = 'payment_pending';
    case InProgress = 'in_progress';
    case Review = 'review';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lead => 'Lead',
            self::ProposalSent => 'Proposal Sent',
            self::Approved => 'Approved',
            self::PaymentPending => 'Payment Pending',
            self::InProgress => 'In Progress',
            self::Review => 'Review',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Lead => 'gray',
            self::ProposalSent => 'info',
            self::Approved => 'primary',
            self::PaymentPending => 'warning',
            self::InProgress => 'info',
            self::Review => 'warning',
            self::Completed => 'success',
            self::Cancelled => 'danger',
        };
    }

    /** Statuses that count as live work on the dashboard. */
    public static function active(): array
    {
        return [self::Approved, self::PaymentPending, self::InProgress, self::Review];
    }
}
