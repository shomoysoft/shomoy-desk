<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum ActivityType: string implements HasColor, HasIcon, HasLabel
{
    case Note = 'note';
    case Meeting = 'meeting';
    case Call = 'call';
    case Status = 'status';
    case Proposal = 'proposal';
    case Invoice = 'invoice';
    case Payment = 'payment';
    case Document = 'document';
    case System = 'system';

    public function getLabel(): string
    {
        return match ($this) {
            self::Note => 'Note',
            self::Meeting => 'Meeting',
            self::Call => 'Call',
            self::Status => 'Status Change',
            self::Proposal => 'Proposal',
            self::Invoice => 'Payment Request',
            self::Payment => 'Payment',
            self::Document => 'Document',
            self::System => 'System',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Payment => 'success',
            self::Status => 'primary',
            self::Invoice => 'warning',
            self::Proposal, self::Document => 'info',
            default => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Note => Heroicon::OutlinedPencilSquare,
            self::Meeting => Heroicon::OutlinedUserGroup,
            self::Call => Heroicon::OutlinedPhone,
            self::Status => Heroicon::OutlinedCheckCircle,
            self::Proposal => Heroicon::OutlinedDocumentText,
            self::Invoice => Heroicon::OutlinedReceiptPercent,
            self::Payment => Heroicon::OutlinedBanknotes,
            self::Document => Heroicon::OutlinedPaperClip,
            self::System => Heroicon::OutlinedSparkles,
        };
    }

    /** Types a user can log by hand. */
    public static function manual(): array
    {
        return collect([self::Note, self::Meeting, self::Call])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }
}
