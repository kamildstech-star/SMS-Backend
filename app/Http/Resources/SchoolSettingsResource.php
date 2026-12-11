<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class SchoolSettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'school_name' => $request->user()->school()->value('name'),
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'office_email' => $this->office_email,
            'office_phone' => $this->office_phone,
            'office_address' => $this->office_address,
        ];
    }
}
