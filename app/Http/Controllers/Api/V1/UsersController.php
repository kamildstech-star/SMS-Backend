<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\AccessAdministration;
use App\Http\Requests\UserWriteRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class UsersController
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', User::class);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $request->user()->school->users()->with('roles');
        if (! empty($filters['q'])) {
            $pattern = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$pattern]));
        }

        return UserResource::collection($query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 20)->withQueryString());
    }

    public function show(Request $request, int $id): UserResource
    {
        Gate::authorize('viewAny', User::class);
        $user = $request->user()->school->users()->with('roles')->whereKey($id)->firstOrFail();
        Gate::authorize('view', $user);

        return new UserResource($user);
    }

    public function store(UserWriteRequest $request, AccessAdministration $service)
    {
        $resource = new UserResource($service->createUser($request->user(), $request->validated()));

        return $resource->response()->setStatusCode(201);
    }

    public function update(UserWriteRequest $request, int $id, AccessAdministration $service): UserResource
    {
        return new UserResource($service->updateUser($request->user(), $id, $request->validated()));
    }
}
