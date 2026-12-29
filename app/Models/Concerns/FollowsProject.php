<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Proposals, payment requests and payments are visible to whoever can see their project. */
trait FollowsProject
{
    /** @param  Builder<static>  $query */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->whereHas('project', fn (Builder $project) => $project->visibleTo($user));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || (bool) $this->project?->isVisibleTo($user);
    }
}
