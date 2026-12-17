<?php

namespace App\Domain\Portal;

final class PortalPermissions
{
    public const VIEW = 'portal.view';

    public const IDENTITY = 'portal.identity.manage';

    public const COMMUNICATE = 'portal.communicate.manage';

    public const ANNOUNCEMENTS = 'portal.announcements.view';

    public const FAMILY_ROLES = ['parent', 'student'];

    public const CAPABILITIES = [
        self::VIEW => 'View a verified family portal account',
        self::IDENTITY => 'Verify or revoke a school portal account link',
        self::COMMUNICATE => 'Manage school announcements, notifications and family requests',
        self::ANNOUNCEMENTS => 'Read authorized staff announcements',
    ];
}
