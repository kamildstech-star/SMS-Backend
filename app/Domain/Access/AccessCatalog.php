<?php

namespace App\Domain\Access;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Assessments\AssessmentPermissions;
use App\Domain\Attendance\AttendanceAccess;
use App\Domain\Fees\FeeAccess;
use App\Domain\HumanResources\PhaseNinePermissions;
use App\Domain\Portal\PortalPermissions;
use App\Domain\SchoolOperations\PhaseTenPermissions;
use App\Domain\Students\StudentAccess;
use App\Domain\Teaching\TeachingAccess;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use Illuminate\Support\Facades\DB;

final class AccessCatalog
{
    public const SCHOOL_CODE = 'primary';

    public const CAPABILITIES = [
        'users.view' => 'View users',
        'users.create' => 'Create users',
        'users.update' => 'Edit users and account status',
        'roles.view' => 'View roles and permissions',
        'roles.create' => 'Create roles',
        'roles.update' => 'Edit roles',
        'settings.view' => 'View global settings',
        'settings.update' => 'Edit global settings',
        AcademicCatalog::VIEW => 'View academic configuration',
        AcademicCatalog::MANAGE => 'Manage academic configuration',
        AcademicCatalog::ACTIVATE => 'Activate academic year (School Admin only)',
        AcademicCatalog::CLOSE => 'Close academic year (School Admin only)',
        ...StudentAccess::CAPABILITIES,
        ...FeeAccess::CAPABILITIES,
        ...AttendanceAccess::CAPABILITIES,
        ...AssessmentPermissions::CAPABILITIES,
        ...TeachingAccess::PERMISSIONS,
        ...PortalPermissions::CAPABILITIES,
        ...PhaseNinePermissions::CAPABILITIES,
        ...PhaseTenPermissions::CAPABILITIES,
        'stripe.testing.view' => 'View Stripe sandbox reconciliation',
    ];

    public static function initialize(): School
    {
        return DB::transaction(function (): School {
            $school = School::query()->firstOrCreate(['code' => self::SCHOOL_CODE], ['name' => 'School Management System']);
            $school = School::query()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            $school->settings()->firstOrCreate([], ['timezone' => 'Asia/Karachi', 'currency' => 'PKR']);

            $now = [];
            $familyGrant = null;
            foreach (self::CAPABILITIES as $name => $label) {
                $id = Permission::query()->updateOrCreate(['name' => $name], ['label' => $label])->id;
                if ($name === PortalPermissions::VIEW) {
                    $familyGrant = $id;
                } elseif (! in_array($name, PhaseTenPermissions::EXPLICIT_ONLY, true)) {
                    $now[] = $id;
                }
            }

            foreach ([
                Role::ADMINISTRATOR => 'School Admin',
                'principal' => 'Principal',
                'receptionist' => 'Receptionist',
                'accountant' => 'Accountant',
                'teacher' => 'Teacher',
                'hr-manager' => 'HR Manager',
                'librarian' => 'Librarian',
                'transport-manager' => 'Transport Manager',
                'parent' => 'Parent',
                'student' => 'Student',
            ] as $slug => $name) {
                $role = $school->roles()->firstOrCreate(['slug' => $slug], ['name' => $name, 'is_system' => true]);
                if ($slug === Role::ADMINISTRATOR) {
                    $role->permissions()->sync($now);
                } elseif (in_array($slug, PortalPermissions::FAMILY_ROLES, true)) {
                    $role->permissions()->syncWithoutDetaching([$familyGrant]);
                }
            }

            return $school;
        }, 3);
    }
}
