<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** What a contact person decides or handles in the business. */
enum ContactRole: string implements HasLabel
{
    case DecisionMaker = 'decision_maker';
    case Operations = 'operations';
    case Accounts = 'accounts';
    case Technical = 'technical';
    case Production = 'production';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::DecisionMaker => 'Decision maker',
            self::Operations => 'Operations',
            self::Accounts => 'Accounts / finance',
            self::Technical => 'IT / technical',
            self::Production => 'Production',
            self::Other => 'Other',
        };
    }
}
