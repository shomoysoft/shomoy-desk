<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Contacts, activities and requirements follow the lead or client they belong to. */
abstract class BusinessRecordPolicy
{
    /** These lists are only shown inside a lead or client the user can already open. */
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionSection::Leads) || $user->hasPermission(PermissionSection::Clients);
    }

    public function view(User $user, Model $record): bool
    {
        return $this->allows($user, $record, 'view');
    }

    /** Adding a record also needs edit access to the lead or client, which the list itself checks. */
    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionSection::Leads, 'edit') || $user->hasPermission(PermissionSection::Clients, 'edit');
    }

    public function update(User $user, Model $record): bool
    {
        return $this->allows($user, $record, 'edit');
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->allows($user, $record, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    protected function allows(User $user, Model $record, string $action): bool
    {
        return ($record->lead_id && $user->hasPermission(PermissionSection::Leads, $action) && $record->lead?->isVisibleTo($user))
            || ($record->client_id && $user->hasPermission(PermissionSection::Clients, $action) && $record->client?->isVisibleTo($user));
    }
}
