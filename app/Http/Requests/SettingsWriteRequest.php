<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class SettingsWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && $this->user()->allows('settings.update');
    }

    public function rules(): array
    {
        return [
            'school_name' => ['sometimes', 'required', 'string', 'max:160'],
            'timezone' => ['sometimes', 'required', 'timezone:all'],
            'currency' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{3}$/D'],
        ];
    }
}
