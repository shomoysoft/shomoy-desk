<?php

namespace App\Policies;

use App\Enums\PermissionSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Prepared questions are part of the lead. */
class LeadQuestionPolicy extends RecordPolicy
{
    protected function section(): PermissionSection
    {
        return PermissionSection::Leads;
    }

    /** Whoever can prepare questions can take one back, until there is an answer or a follow-up question. */
    public function delete(User $user, ?Model $record = null): bool
    {
        return $this->update($user, $record) && (! $record || ($record->answers->isEmpty() && $record->followUps->isEmpty()));
    }
}
