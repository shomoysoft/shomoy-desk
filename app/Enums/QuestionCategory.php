<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** What a discovery question is about. */
enum QuestionCategory: string implements HasLabel
{
    case General = 'general';
    case BusinessOperations = 'business_operations';
    case Inventory = 'inventory';
    case Sales = 'sales';
    case Purchase = 'purchase';
    case Accounts = 'accounts';
    case Hr = 'hr';
    case Production = 'production';
    case Technical = 'technical';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::BusinessOperations => 'Business Operations',
            self::Hr => 'HR',
            default => $this->name,
        };
    }
}
