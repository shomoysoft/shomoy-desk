<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class ContactPolicy extends BusinessRecordPolicy
{
    /** Someone we talked to is made inactive instead, and a business keeps its primary contact. */
    public function delete(User $user, Model $record): bool
    {
        return parent::delete($user, $record) && ! $record->isPrimary() && ! $record->hasHistory();
    }
}
