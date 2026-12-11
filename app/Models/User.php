<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

final class User extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'session_epoch'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'password' => 'hashed', 'session_epoch' => 'integer'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->whereExists(function ($query) {
            $query->selectRaw('1')->from('users as role_holders')
                ->whereColumn('role_holders.id', 'role_user.user_id')
                ->whereColumn('role_holders.school_id', 'roles.school_id');
        });
    }

    /** @return list<string> */
    public function permissionNames(): array
    {
        return $this->loadMissing('roles.permissions')->roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()->sort()->values()->all();
    }

    public function allows(string $permission): bool
    {
        return $this->is_active && in_array($permission, $this->permissionNames(), true);
    }

    public function isSchoolAdmin(): bool
    {
        return $this->is_active && $this->loadMissing('roles')->roles
            ->contains(fn (Role $role) => $role->is_system && $role->slug === Role::ADMINISTRATOR);
    }
}
