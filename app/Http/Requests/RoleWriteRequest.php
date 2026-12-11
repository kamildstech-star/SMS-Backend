<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class RoleWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && $this->user()->allows($this->isMethod('POST') ? 'roles.create' : 'roles.update');
    }

    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'required', 'string', 'max:100'],
            'permission_ids' => ['sometimes', 'array', 'max:128'],
            'permission_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }
}
