<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\User;

/** Shared policy for business records: the user's role decides, per section of the app. */
abstract class RecordPolicy
{
    abstract protected function section(): PermissionSection;

    public function viewAny(User $user): bool
    {
        return $user->hasPermission($this->section(), 'view');
    }

    public function view(User $user): bool
    {
        return $user->hasPermission($this->section(), 'view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission($this->section(), 'create');
    }

    public function replicate(User $user): bool
    {
        return $this->create($user);
    }

    public function update(User $user): bool
    {
        return $user->hasPermission($this->section(), 'edit');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission($this->section(), 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $this->delete($user);
    }
}
