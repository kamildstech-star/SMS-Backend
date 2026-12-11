<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ProfileWriteRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:140']];
    }
}
