<?php

namespace App\Domain\HR;

use App\Domain\Access\AccessAdministration;
use App\Domain\Portal\PortalAccess;
use App\Models\School;
use App\Models\User;
use Closure;

final class HrAccess
{
    public function __construct(private readonly AccessAdministration $access) {}

    public function allow(User $actor, string $permission): void
    {
        abort_unless($actor->allows($permission) && ! PortalAccess::hasFamilyRole($actor), 403);
    }

    public function write(User $actor, string $permission, Closure $work): mixed
    {
        $this->allow($actor, $permission);

        return $this->access->write($actor, function (School $school, User $current) use ($permission, $work) {
            $this->allow($current, $permission);

            return $work($school, $current);
        });
    }

    public static function paging(): array
    {
        return ['page' => ['integer', 'min:1', 'max:100000'], 'per_page' => ['integer', 'between:1,100']];
    }
}
