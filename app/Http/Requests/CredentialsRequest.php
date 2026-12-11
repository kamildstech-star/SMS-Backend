<?php

namespace App\Http\Requests;

use App\Support\Passwords;
use Illuminate\Foundation\Http\FormRequest;

final class CredentialsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        $email = ['required', 'email:rfc', 'max:254'];

        return match ($this->route()?->getName()) {
            'login' => ['email' => $email, 'password' => ['required', 'string', 'max:72']],
            'password.reset' => ['email' => $email, 'token' => ['required', 'string', 'max:255'], 'password' => Passwords::rules()],
            default => ['email' => $email],
        };
    }
}
