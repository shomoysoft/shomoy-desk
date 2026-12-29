<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\Client;
use App\Models\User;

/** The role decides what an employee can do, and only with the clients assigned to them. */
class ClientPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Clients;
    }

    public function view(User $user, ?Client $client = null): bool
    {
        return parent::view($user) && ($client?->isVisibleTo($user) ?? true);
    }

    public function update(User $user, ?Client $client = null): bool
    {
        return parent::update($user) && ($client?->isVisibleTo($user) ?? true);
    }

    public function delete(User $user, ?Client $client = null): bool
    {
        return parent::delete($user) && ($client?->isVisibleTo($user) ?? true);
    }
}
