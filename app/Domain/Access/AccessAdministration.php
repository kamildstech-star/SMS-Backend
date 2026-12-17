<?php

namespace App\Domain\Access;

use App\Domain\Portal\PortalAccess;
use App\Domain\Portal\PortalIdentities;
use App\Domain\Portal\PortalPermissions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolSetting;
use App\Models\User;
use App\Support\Audit;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccessAdministration
{
    /** Serialize school access writes; re-check current privileges under the lock. */
    public function write(User $actor, Closure $operation): mixed
    {
        return DB::transaction(function () use ($actor, $operation) {
            $school = School::query()->whereKey($actor->school_id)->lockForUpdate()->firstOrFail();
            $current = $school->users()->whereKey($actor->id)->firstOrFail();
            abort_unless($current->is_active && $current->session_epoch === $actor->session_epoch, 401, 'Please sign in again.');

            return $operation($school, $current);
        }, 3);
    }

    public function createUser(User $actor, array $input): User
    {
        return $this->write($actor, function (School $school, User $current) use ($input) {
            Gate::forUser($current)->authorize('create', User::class);
            $this->uniqueEmail($input['email']);
            $roles = $this->scopedRoles($school, $input['role_ids'] ?? []);
            $this->requireSeparateFamilyRole($roles);
            $this->mayAssignRoles($current, $roles);
            $user = $school->users()->create(Arr::only($input, ['name', 'email', 'password', 'is_active']));
            $user->roles()->sync($roles->modelKeys());
            Audit::record($school->id, $current->id, 'user.created', 'user', $user->id, [
                'role_ids' => $roles->modelKeys(),
            ]);

            return $user->refresh()->load('roles');
        });
    }

    public function updateUser(User $actor, int $id, array $input): User
    {
        return $this->write($actor, function (School $school, User $current) use ($id, $input) {
            $target = $school->users()->whereKey($id)->firstOrFail();
            Gate::forUser($current)->authorize('update', $target);
            $beforeRoles = $target->roles()->with('permissions')->orderBy('roles.id')->get();
            $this->mayAssignRoles($current, $beforeRoles);
            $afterRoles = array_key_exists('role_ids', $input)
                ? $this->scopedRoles($school, $input['role_ids'])
                : $beforeRoles;
            if (array_key_exists('role_ids', $input)) {
                $this->requireSeparateFamilyRole($afterRoles);
            }
            $this->mayAssignRoles($current, $afterRoles);
            $rolesChanged = $beforeRoles->modelKeys() !== $afterRoles->modelKeys();
            $verifiedAddress = PortalAccess::emailFingerprint($target);
            $target->fill(Arr::only($input, ['name', 'email', 'password', 'is_active']));
            if ($target->id === $current->id && ($rolesChanged || $target->isDirty(['is_active', 'email', 'password']))) {
                abort(409, 'Your own roles, account status and sign-in details cannot be changed here.');
            }
            if ($target->isDirty('email')) {
                $this->uniqueEmail($target->email, $target->id);
            }
            $hadAdmin = $this->hasAdminRole($beforeRoles) && $target->getOriginal('is_active');
            $willHaveAdmin = $this->hasAdminRole($afterRoles) && $target->is_active;
            if ($hadAdmin && ! $willHaveAdmin) {
                $remaining = $school->users()->where('is_active', true)->whereKeyNot($target->id)
                    ->whereHas('roles', fn ($q) => $q->where('roles.slug', Role::ADMINISTRATOR)->where('roles.is_system', true))
                    ->exists();
                abort_unless($remaining, 409, 'The school must keep at least one active School Admin.');
            }

            $fields = array_keys($target->getDirty());
            if ($rolesChanged || $target->isDirty(['is_active', 'email', 'password'])) {
                Sessions::invalidate($target);
                Sessions::clearResetTokens($target->getOriginal('email'), $target->email);
            }
            if ($target->isDirty('email') && ! hash_equals($verifiedAddress, PortalAccess::emailFingerprint($target))) {
                PortalIdentities::revokeForAddressChange($school, $current, $target);
            }
            $target->save();
            if ($rolesChanged) {
                $target->roles()->sync($afterRoles->modelKeys());
                $fields[] = 'roles';
            }
            if ($fields !== []) {
                Audit::record($school->id, $current->id, 'user.updated', 'user', $target->id, [
                    'fields' => $fields, 'is_active' => $target->is_active,
                ]);
            }

            return $target->refresh()->load('roles');
        });
    }

    public function saveRole(User $actor, ?int $id, array $input): Role
    {
        return $this->write($actor, function (School $school, User $current) use ($id, $input) {
            $role = $id === null ? $school->roles()->make(['is_system' => false]) : $school->roles()->whereKey($id)->firstOrFail();
            if ($id === null) {
                Gate::forUser($current)->authorize('create', Role::class);
            } else {
                Gate::forUser($current)->authorize('update', $role);
                abort_if($role->is_system && $role->slug === Role::ADMINISTRATOR, 409, 'The School Admin role cannot be modified.');
                $this->mayAssignRoles($current, collect([$role]));
            }
            if (isset($input['name'])) {
                if ($role->is_system && $role->name !== $input['name']) {
                    abort(409, 'System role names cannot be changed.');
                }
                // Stable role slugs are assigned at creation, not on rename.
                $slug = $role->slug ?? Str::slug($input['name']);
                if ($slug === '' || strlen($slug) > 80) {
                    throw ValidationException::withMessages(['name' => 'Choose a role name with letters or numbers and a shorter identifier.']);
                }
                if ($school->roles()->when($id !== null, fn ($q) => $q->whereKeyNot($id))
                    ->where(fn ($q) => $q->where('name', $input['name'])->orWhere('slug', $slug))->exists()) {
                    throw ValidationException::withMessages(['name' => 'A role with this name or identifier already exists.']);
                }
                $role->fill(['name' => $input['name'], 'slug' => $slug]);
            }

            if (array_key_exists('permission_ids', $input)) {
                $ids = Permission::query()->whereIn('id', $input['permission_ids'])->pluck('name', 'id');
                if ($ids->count() !== count($input['permission_ids'])) {
                    throw ValidationException::withMessages(['permission_ids' => 'Choose permission IDs from the permission list.']);
                }
                $familyRole = $role->is_system && in_array($role->slug, PortalPermissions::FAMILY_ROLES, true);
                abort_if($familyRole && $ids->values()->all() !== [PortalPermissions::VIEW], 409,
                    'Parent and Student roles must have only the family-portal permission.');
                abort_if(! $familyRole && $ids->contains(PortalPermissions::VIEW), 409,
                    'Only the built-in Parent and Student roles have family-portal access.');
                abort_if(! $current->isSchoolAdmin() && $ids->diff($current->permissionNames())->isNotEmpty(), 403,
                    'You cannot grant a permission that you do not hold.');
            }
            $role->save();
            if (isset($ids)) {
                $role->permissions()->sync($ids->keys()->all());
            }
            Audit::record($school->id, $current->id, $id === null ? 'role.created' : 'role.updated', 'role', $role->id, [
                'fields' => array_keys($input),
            ]);

            return $role->refresh()->load('permissions');
        });
    }

    public function settings(User $actor, array $input): SchoolSetting
    {
        return $this->write($actor, function (School $school, User $current) use ($input) {
            $settings = $school->settings()->firstOrFail();
            Gate::forUser($current)->authorize('update', $settings);
            if (isset($input['school_name'])) {
                $school->update(['name' => $input['school_name']]);
            }
            $settings->update(Arr::only($input, ['timezone', 'currency', 'office_email', 'office_phone', 'office_address']));
            if ($input !== []) {
                Audit::record($school->id, $current->id, 'settings.updated', 'school', $school->id, [
                    'fields' => array_keys($input),
                ]);
            }

            return $settings;
        });
    }

    private function scopedRoles(School $school, array $ids): \Illuminate\Database\Eloquent\Collection
    {
        $roles = $school->roles()->whereIn('id', $ids)->with('permissions')->orderBy('id')->get();
        if ($roles->count() !== count($ids)) {
            throw ValidationException::withMessages(['role_ids' => 'Choose roles from this school.']);
        }

        return $roles;
    }

    private function requireSeparateFamilyRole(Collection $roles): void
    {
        $family = $roles->contains(fn (Role $r) => $r->is_system && in_array($r->slug, PortalPermissions::FAMILY_ROLES, true));
        abort_if($family && $roles->count() !== 1, 409, 'A Parent or Student account cannot also hold another role.');
    }

    private function hasAdminRole(Collection $roles): bool
    {
        return $roles->contains(fn (Role $role) => $role->is_system && $role->slug === Role::ADMINISTRATOR);
    }

    private function mayAssignRoles(User $actor, Collection $roles): void
    {
        if ($actor->isSchoolAdmin()) {
            return;
        }
        abort_if($this->hasAdminRole($roles) || $roles->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->diff($actor->permissionNames())->isNotEmpty(), 403, 'You cannot manage roles above your own access.');
    }

    private function uniqueEmail(string $email, ?int $except = null): void
    {
        if (User::query()->where('email', $email)->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['email' => 'A user with this email already exists.']);
        }
    }
}
