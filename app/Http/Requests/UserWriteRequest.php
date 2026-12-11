<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\Passwords;
use Illuminate\Foundation\Http\FormRequest;

final class UserWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && $this->user()->allows($this->isMethod('POST') ? 'users.create' : 'users.update');
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        $creation = $this->isMethod('POST');

        return [
            'name' => [$creation ? 'required' : 'sometimes', 'required', 'string', 'max:140'],
            'email' => [$creation ? 'required' : 'sometimes', 'required', 'email:rfc', 'max:254'],
            'password' => Passwords::rules($creation),
            'role_ids' => ['sometimes', 'array', 'max:32'],
            'role_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
