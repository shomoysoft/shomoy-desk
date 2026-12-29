<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class LeadPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Leads;
    }
}
