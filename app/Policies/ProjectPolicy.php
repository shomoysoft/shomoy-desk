<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class ProjectPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Projects;
    }
}
