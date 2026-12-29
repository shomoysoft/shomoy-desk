<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\Document;
use App\Models\User;

/** Files of a lead follow the lead; proposals, payment requests and receipts follow their own section. */
class DocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionSection::Documents, 'view');
    }

    public function view(User $user, Document $document): bool
    {
        // Until a lead is converted, its files are only for the person it is assigned to.
        if ($document->lead_id && ! $document->client_id && ! $document->lead?->isVisibleTo($user)) {
            return false;
        }

        $section = $document->category->section();

        return $section ? $user->hasPermission($section, 'view') : $this->allows($user, $document, 'view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionSection::Documents, 'create');
    }

    public function update(User $user, Document $document): bool
    {
        return $this->view($user, $document) && $this->allows($user, $document, 'edit');
    }

    public function delete(User $user, Document $document): bool
    {
        return $this->view($user, $document) && $this->allows($user, $document, 'delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }

    private function allows(User $user, Document $document, string $action): bool
    {
        return $user->hasPermission(PermissionSection::Documents, $action)
            || ($document->lead_id && $user->hasPermission(PermissionSection::Leads, $action) && $document->lead?->isVisibleTo($user));
    }
}
