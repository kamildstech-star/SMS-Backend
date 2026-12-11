<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\AccessAdministration;
use App\Http\Requests\RoleWriteRequest;
use App\Http\Resources\PermissionResource;
use App\Http\Resources\RoleResource;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class RolesController
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $assignable = $request->boolean('assignable');
        if ($assignable) {
            abort_unless($actor->allows('users.create') || $actor->allows('users.update'), 403);
        } else {
            Gate::authorize('viewAny', Role::class);
        }
        $roles = $actor->school->roles()->with('permissions')->orderBy('name')->get();
        if ($assignable && ! $actor->isSchoolAdmin()) {
            $roles = $roles->filter(fn (Role $role) => $role->slug !== Role::ADMINISTRATOR &&
                $role->permissions->pluck('name')->diff($actor->permissionNames())->isEmpty())->values();
        }

        return RoleResource::collection($roles);
    }

    public function show(Request $request, int $id): RoleResource
    {
        Gate::authorize('viewAny', Role::class);
        $role = $request->user()->school->roles()->with('permissions')->whereKey($id)->firstOrFail();
        Gate::authorize('view', $role);

        return new RoleResource($role);
    }

    public function permissions()
    {
        Gate::authorize('viewAny', Role::class);

        return PermissionResource::collection(Permission::query()->orderBy('name')->get());
    }

    public function store(RoleWriteRequest $request, AccessAdministration $service)
    {
        return (new RoleResource($service->saveRole($request->user(), null, $request->validated())))
            ->response()->setStatusCode(201);
    }

    public function update(RoleWriteRequest $request, int $id, AccessAdministration $service): RoleResource
    {
        return new RoleResource($service->saveRole($request->user(), $id, $request->validated()));
    }
}
