<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

final class RolePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->allows('roles.view');
    }

    public function view(User $actor, Role $role): bool
    {
        return $actor->school_id === $role->school_id && $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->allows('roles.create');
    }

    public function update(User $actor, Role $role): bool
    {
        return $actor->school_id === $role->school_id && $actor->allows('roles.update');
    }
}
