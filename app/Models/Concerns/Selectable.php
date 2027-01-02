<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** For models with a visibleTo() scope that are picked in a dropdown. */
trait Selectable
{
    /**
     * What the user can pick, plus the record that is already picked, even if it is not theirs.
     *
     * For admins visibleTo() adds no condition, and adding "or the picked one" to nothing would leave only that one.
     *
     * @param  Builder<static>  $query
     */
    public function scopeSelectableBy(Builder $query, User $user, ?int $selected = null): void
    {
        if (! $user->isAdmin()) {
            $query->where(fn (Builder $q) => $q->visibleTo($user)
                ->when($selected, fn (Builder $q) => $q->orWhere($this->getQualifiedKeyName(), $selected)));
        }
    }
}
