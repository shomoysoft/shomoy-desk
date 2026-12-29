<?php

namespace App\Policies;

use App\Enums\PermissionSection;

/** The document checklist is part of the lead. */
class DocumentRequestPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Leads;
    }
}
