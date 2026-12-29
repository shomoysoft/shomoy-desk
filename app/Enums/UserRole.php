<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum UserRole: string implements HasColor, HasLabel
{
    /** Full access, including users, roles and settings. */
    case Admin = 'admin';

    /** An employee: sees only what their Role allows. */
    case Staff = 'staff';

    public function getLabel(): string
    {
        return $this === self::Admin ? 'Admin' : 'Employee';
    }

    public function getColor(): string
    {
        return $this === self::Admin ? 'primary' : 'gray';
    }
}
