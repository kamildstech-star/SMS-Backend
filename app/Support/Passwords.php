<?php

namespace App\Support;

use Closure;
use Illuminate\Validation\Rules\Password;

final class Passwords
{
    public static function rules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'sometimes', 'string', 'confirmed', Password::min(12),
            static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('The password must be at most 72 bytes and contain no null characters.');
                }
            },
        ];
    }

    public static function acceptable(string $value): bool
    {
        return mb_strlen($value) >= 12 && strlen($value) <= 72 && ! str_contains($value, "\0");
    }
}
