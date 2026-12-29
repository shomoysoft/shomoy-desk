<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class ClientPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Clients;
    }
}
