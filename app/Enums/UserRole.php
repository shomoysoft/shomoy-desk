<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum UserRole: string implements HasColor, HasLabel
{
    /** Full access: users, settings and deleting records. */
    case Admin = 'admin';

    /** Day-to-day work: create and edit, but no deletes, users or settings. */
    case Staff = 'staff';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return $this === self::Admin ? 'primary' : 'gray';
    }
}
