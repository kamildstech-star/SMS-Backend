<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class SessionUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return array_merge((new UserResource($this->resource))->toArray($request), [
            'school_id' => $this->school_id,
            'school' => ['id' => $this->school->id, 'name' => $this->school->name],
            'permissions' => $this->resource->permissionNames(),
            'is_school_admin' => $this->resource->isSchoolAdmin(),
        ]);
    }
}
