<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** How far we are with a question prepared for a lead. */
enum QuestionStatus: string implements HasColor, HasLabel
{
    case NotAsked = 'not_asked';
    case Answered = 'answered';
    case NeedsClarification = 'needs_clarification';
    case NotApplicable = 'not_applicable';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotAsked => 'Unanswered',
            self::Answered => 'Answered',
            self::NeedsClarification => 'Needs Clarification',
            self::NotApplicable => 'Not Applicable',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NotAsked, self::NotApplicable => 'gray',
            self::Answered => 'success',
            self::NeedsClarification => 'warning',
        };
    }

    /** Statuses that still need a talk with the lead. @return array<int, self> */
    public static function open(): array
    {
        return [self::NotAsked, self::NeedsClarification];
    }
}
