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
    case WhatsApp = 'whatsapp';
    case Messenger = 'messenger';
    case OnlineMeeting = 'online_meeting';
    case Email = 'email';
    case Other = 'other';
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
            self::Meeting => 'Physical Meeting',
            self::Call => 'Phone Call',
            self::WhatsApp => 'WhatsApp',
            self::Messenger => 'Facebook Messenger',
            self::OnlineMeeting => 'Google Meet / Online',
            self::Email => 'Email',
            self::Other => 'Other',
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
            self::WhatsApp, self::Messenger, self::Other => Heroicon::OutlinedChatBubbleLeftRight,
            self::OnlineMeeting => Heroicon::OutlinedVideoCamera,
            self::Email => Heroicon::OutlinedEnvelope,
            self::Status => Heroicon::OutlinedCheckCircle,
            self::Proposal => Heroicon::OutlinedDocumentText,
            self::Invoice => Heroicon::OutlinedReceiptPercent,
            self::Payment => Heroicon::OutlinedBanknotes,
            self::Document => Heroicon::OutlinedPaperClip,
            self::System => Heroicon::OutlinedSparkles,
        };
    }

    /** Types where we actually talked to the client or lead. */
    public static function contacts(): array
    {
        return [self::Call, self::WhatsApp, self::Messenger, self::OnlineMeeting, self::Meeting, self::Email, self::Other];
    }

    /** Types that are planned with an agenda, as options for a select. @return array<string, string> */
    public static function meetings(): array
    {
        return collect([self::Meeting, self::OnlineMeeting])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }

    /** Calls and messages come in or go out; meetings and notes do not. */
    public function hasDirection(): bool
    {
        return in_array($this, [self::Call, self::WhatsApp, self::Messenger, self::Email, self::Other], true);
    }

    /** Ways a contact can prefer to be reached, as options for a select. @return array<string, string> */
    public static function channels(): array
    {
        return collect([self::Call, self::WhatsApp, self::Messenger, self::Email])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }

    /** Types a user can log by hand. */
    public static function manual(): array
    {
        return collect([self::Note, ...self::contacts()])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }
}
