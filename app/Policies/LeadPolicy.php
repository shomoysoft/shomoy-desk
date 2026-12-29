<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\Lead;
use App\Models\User;

class LeadPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Leads;
    }

    /** Only admins and the person who has the lead decide who else gets it, not the colleagues it is shared with. */
    public function handOver(User $user, Lead $lead): bool
    {
        return $this->update($user, $lead) && ($user->isAdmin() || $lead->assigned_to === $user->id);
    }
}
