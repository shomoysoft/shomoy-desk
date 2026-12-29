<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where a client requirement stands. */
enum RequirementStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Confirmed = 'confirmed';
    case PendingClarification = 'pending_clarification';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Rejected = 'rejected';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'Proposed',
            self::Confirmed => 'Confirmed',
            self::PendingClarification => 'Pending Clarification',
            self::InProgress => 'In Progress',
            self::Done => 'Done',
            self::Rejected => 'Rejected',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'gray',
            self::Confirmed => 'primary',
            self::PendingClarification => 'warning',
            self::InProgress => 'info',
            self::Done => 'success',
            self::Rejected => 'danger',
        };
    }

    /** Statuses for a requirement that was just written down. @return array<int, self> */
    public static function discovery(): array
    {
        return [self::New, self::Confirmed, self::PendingClarification];
    }
}
