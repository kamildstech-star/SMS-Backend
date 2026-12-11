<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\AccessAdministration;
use App\Http\Requests\ProfileWriteRequest;
use App\Http\Resources\SessionUserResource;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;

final class ProfileController
{
    public function show(Request $request): SessionUserResource
    {
        return new SessionUserResource($request->user());
    }

    public function update(ProfileWriteRequest $request, AccessAdministration $service): SessionUserResource
    {
        $user = $service->write($request->user(), function (School $school, User $current) use ($request) {
            $current->fill($request->validated());
            if ($current->isDirty('name')) {
                $current->save();
                Audit::record($school->id, $current->id, 'profile.updated', 'user', $current->id, ['fields' => ['name']]);
            }

            return $current;
        });

        return new SessionUserResource($user);
    }
}
