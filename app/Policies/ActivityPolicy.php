<?php

namespace App\Policies;

use App\Enums\ActivityType;
use App\Enums\PermissionSection;
use App\Models\Activity;
use App\Models\User;

/** Timeline entries follow the lead, project or client they are written on. */
class ActivityPolicy
{
    /** Timelines are only shown inside a record the user can already open. */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Activity $activity): bool
    {
        return $this->allows($user, $activity, 'view');
    }

    /** Adding an entry also needs edit access to the record, which the timeline itself checks. */
    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Activity $activity): bool
    {
        return $this->allows($user, $activity, 'edit');
    }

    /** What somebody scheduled or wrote themselves can be deleted with edit access. */
    public function delete(User $user, Activity $activity): bool
    {
        $isOwn = $activity->user_id === $user->id
            && ($activity->is_planned || array_key_exists($activity->type->value, ActivityType::manual()));

        return $this->allows($user, $activity, 'delete') || ($isOwn && $this->update($user, $activity));
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    private function allows(User $user, Activity $activity, string $action): bool
    {
        return ($activity->lead_id && $user->hasPermission(PermissionSection::Leads, $action) && $activity->lead?->isVisibleTo($user))
            || ($activity->project_id && $user->hasPermission(PermissionSection::Projects, $action) && $activity->project?->isVisibleTo($user))
            || ($activity->client_id && $user->hasPermission(PermissionSection::Clients, $action) && $activity->client?->isVisibleTo($user));
    }
}
