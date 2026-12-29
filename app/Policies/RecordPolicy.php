<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Shared policy for business records: the user's role decides per section, and employees reach only their own work. */
abstract class RecordPolicy
{
    abstract protected function section(): PermissionSection;

    public function viewAny(User $user): bool
    {
        return $user->hasPermission($this->section(), 'view');
    }

    public function view(User $user, ?Model $record = null): bool
    {
        return $this->allows($user, 'view', $record);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission($this->section(), 'create');
    }

    public function replicate(User $user, ?Model $record = null): bool
    {
        return $this->allows($user, 'create', $record);
    }

    public function update(User $user, ?Model $record = null): bool
    {
        return $this->allows($user, 'edit', $record);
    }

    public function delete(User $user, ?Model $record = null): bool
    {
        return $this->allows($user, 'delete', $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->delete($user);
    }

    private function allows(User $user, string $action, ?Model $record): bool
    {
        return $user->hasPermission($this->section(), $action) && ($record?->isVisibleTo($user) ?? true);
    }
}
