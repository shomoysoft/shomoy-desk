<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum LeadSource: string implements HasLabel
{
    case Facebook = 'facebook';
    case WhatsApp = 'whatsapp';
    case Phone = 'phone';
    case Referral = 'referral';
    case Website = 'website';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::WhatsApp => 'WhatsApp',
            self::Phone => 'Phone Call',
            default => ucfirst($this->value),
        };
    }
}
