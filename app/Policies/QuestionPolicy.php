<?php

namespace App\Policies;

use App\Models\Question;
use App\Models\User;

/** Admins keep the question bank. Everyone who works on leads can pick from it on the lead itself. */
class QuestionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user): bool
    {
        return $user->isAdmin();
    }

    /** A question that leads were asked is made inactive instead. */
    public function delete(User $user, Question $question): bool
    {
        return $user->isAdmin() && ! $question->leadQuestions()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
