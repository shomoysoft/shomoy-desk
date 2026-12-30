<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where a lead stands. It follows from the interactions and schedules, so nobody has to keep it up to date. */
enum LeadCategory: string implements HasColor, HasLabel
{
    case NotContacted = 'not_contacted';
    case Contacted = 'contacted';
    case Upcoming = 'upcoming';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotContacted => 'Not Contacted',
            self::Contacted => 'Contacted',
            self::Upcoming => 'Upcoming',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NotContacted => 'gray',
            self::Contacted => 'success',
            self::Upcoming => 'info',
        };
    }
}
