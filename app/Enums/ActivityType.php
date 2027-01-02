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
    case MissedCall = 'missed_call';
    case MissedWhatsApp = 'missed_whatsapp';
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
            self::Meeting => 'Meeting in Person',
            self::Call => 'Phone Call',
            self::WhatsApp => 'WhatsApp',
            self::Messenger => 'Facebook Messenger',
            self::OnlineMeeting => 'Google Meet',
            self::Email => 'Email',
            self::Other => 'Other',
            self::MissedCall => 'Phone Call, No Answer',
            self::MissedWhatsApp => 'WhatsApp, No Answer',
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
            self::MissedCall, self::MissedWhatsApp => 'orange',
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
            self::MissedCall, self::MissedWhatsApp => Heroicon::OutlinedPhoneXMark,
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

    /** We tried to reach them and nobody answered, so these never count as contact. @return array<int, self> */
    public static function unanswered(): array
    {
        return [self::MissedCall, self::MissedWhatsApp];
    }

    /** What was used for an attempt nobody answered. Null for every other type. */
    public function triedMethod(): ?self
    {
        return match ($this) {
            self::MissedCall => self::Call,
            self::MissedWhatsApp => self::WhatsApp,
            default => null,
        };
    }

    /** Ways to try to reach someone, as options for a select. @return array<string, string> */
    public static function attempts(): array
    {
        return collect(self::unanswered())
            ->mapWithKeys(fn (self $type) => [$type->value => $type->triedMethod()->getLabel()])
            ->all();
    }

    /** Types to choose from when recording an interaction. @return array<string, string> */
    public static function interactions(): array
    {
        return collect([self::Call, self::WhatsApp, self::OnlineMeeting, self::Meeting, self::Email, self::Other])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->getLabel()])
            ->all();
    }

    /** Ways to get in touch for a planned contact, as options for a select. @return array<string, string> */
    public static function methods(): array
    {
        return collect([self::Call, self::WhatsApp, self::OnlineMeeting, self::Meeting])
            ->mapWithKeys(fn (self $type) => [$type->value => $type->methodLabel()])
            ->all();
    }

    /** Null when it is not a way to get in touch for a planned contact. */
    public function methodLabel(): ?string
    {
        return match ($this) {
            self::Call, self::WhatsApp, self::OnlineMeeting, self::Meeting => $this->getLabel(),
            default => null,
        };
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

    /** Everything people record about the contact with a lead or client, also when nobody answered. @return array<int, string> */
    public static function recorded(): array
    {
        return [...array_keys(self::manual()), ...array_column(self::unanswered(), 'value')];
    }
}
