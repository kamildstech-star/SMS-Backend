<?php

namespace App\Domain\Transport;

use App\Domain\Portal\PortalAccess;
use App\Models\User;

final class TransportAccess
{
    public const VIEW = 'transport.view';

    public const MANAGE = 'transport.manage';

    public static function require(User $actor, bool $manage = false): void
    {
        abort_unless($actor->is_active && ! PortalAccess::hasFamilyRole($actor)
            && $actor->allows(self::VIEW) && (! $manage || $actor->allows(self::MANAGE)),
            403, 'Transport permission is required.');
    }

    public static function paging(): array
    {
        return ['page' => ['sometimes', 'integer', 'between:1,100000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'q' => ['sometimes', 'string', 'max:160']];
    }

    public static function code(): array
    {
        return ['required', 'string', 'max:30', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D'];
    }
}
