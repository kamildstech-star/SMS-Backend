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
            'office_email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:254'],
            'office_phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/\A(?=(?:\D*\d){5})\+?[0-9][0-9 ()-]*\d\z/D'],
            'office_address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
