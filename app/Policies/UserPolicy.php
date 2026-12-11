<?php

namespace App\Policies;

use App\Models\User;

final class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->allows('users.view');
    }

    public function view(User $actor, User $target): bool
    {
        return $actor->school_id === $target->school_id && $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->allows('users.create');
    }

    public function update(User $actor, User $target): bool
    {
        return $actor->school_id === $target->school_id && $actor->allows('users.update');
    }
}
