<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\Lead;
use App\Models\User;

/** The role decides what an employee can do, and only with the leads assigned to them. */
class LeadPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Leads;
    }

    public function view(User $user, ?Lead $lead = null): bool
    {
        return parent::view($user) && ($lead?->isVisibleTo($user) ?? true);
    }

    public function update(User $user, ?Lead $lead = null): bool
    {
        return parent::update($user) && ($lead?->isVisibleTo($user) ?? true);
    }

    public function delete(User $user, ?Lead $lead = null): bool
    {
        return parent::delete($user) && ($lead?->isVisibleTo($user) ?? true);
    }
}
