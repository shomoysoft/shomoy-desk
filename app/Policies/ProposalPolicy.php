<?php

namespace App\Policies;

use App\Enums\PermissionSection;

class ProposalPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Proposals;
    }
}
