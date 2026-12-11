<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\AccessAdministration;
use App\Http\Requests\SettingsWriteRequest;
use App\Http\Resources\SchoolSettingsResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class SettingsController
{
    public function show(Request $request): SchoolSettingsResource
    {
        $settings = $request->user()->school->settings()->firstOrFail();
        Gate::authorize('view', $settings);

        return new SchoolSettingsResource($settings);
    }

    public function update(SettingsWriteRequest $request, AccessAdministration $service): SchoolSettingsResource
    {
        return new SchoolSettingsResource($service->settings($request->user(), $request->validated()));
    }
}
