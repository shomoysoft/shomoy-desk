<?php

namespace App\Policies;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** The person an activity is assigned to can always see it and report progress, even without access to the lead or client. */
class TaskPolicy extends BusinessRecordPolicy
{
    public function viewAny(User $user): bool
    {
        return parent::viewAny($user) || ($user->is_active && Task::where('assigned_to', $user->id)->exists());
    }

    public function view(User $user, Model $record): bool
    {
        return $this->isAssigned($user, $record) || parent::view($user, $record);
    }

    /** Change the status and write completion notes. */
    public function progress(User $user, Task $record): bool
    {
        return $this->isAssigned($user, $record) || $this->update($user, $record);
    }

    /** Completed activities are part of the history. */
    public function delete(User $user, Model $record): bool
    {
        return $record->status !== TaskStatus::Completed && parent::delete($user, $record);
    }

    private function isAssigned(User $user, Task $record): bool
    {
        return $user->is_active && $record->assigned_to === $user->id;
    }
}
