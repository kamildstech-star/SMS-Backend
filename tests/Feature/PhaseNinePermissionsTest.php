<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\HumanResources\PhaseNinePermissions;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseNinePermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_roles_do_not_silently_gain_access_to_staff_or_payroll_records(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $school = AccessCatalog::initialize();
        $catalog = array_keys(PhaseNinePermissions::CAPABILITIES);
        $admin = $school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail();
        $this->assertSame([], array_values(array_diff($catalog, $admin->permissions()->pluck('name')->all())));
        $routes = ['/api/v1/hr/staff', '/api/v1/payroll/runs?month=2026-12', '/api/v1/payroll/runs/1/payslip'];
        foreach ($routes as $route) {
            $this->getJson($route)->assertUnauthorized();
        }
        foreach (['teacher', 'parent', 'student', 'hr-manager', 'accountant', 'principal'] as $key => $slug) {
            $role = $school->roles()->where('slug', $slug)->firstOrFail();
            $this->assertSame([], array_values(array_intersect($catalog, $role->permissions()->pluck('name')->all())));
            $user = $school->users()->create([
                'name' => 'Synthetic role fixture '.$slug, 'email' => 'phase9-role-'.$key.'@example.test',
                'password' => 'Fictional test password only!', 'is_active' => true,
            ]);
            $user->roles()->attach($role->id);
            $this->flushSession();
            $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
            foreach ($routes as $route) {
                $this->getJson($route)->assertForbidden();
            }
        }
    }

    public function test_install_grants_only_protected_administrator_and_is_repeatable(): void
    {
        $school = AccessCatalog::initialize();
        $selected = DB::table('permissions')->whereIn('name', array_keys(PhaseNinePermissions::CAPABILITIES))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $selected)->delete();
        DB::table('permissions')->whereIn('id', $selected)->delete();

        $migration = require database_path('migrations/2026_12_17_130900_install_phase_nine_permissions.php');
        $migration->up();
        $migration->up();

        $rows = DB::table('permission_role as pr')->join('permissions as p', 'p.id', '=', 'pr.permission_id')
            ->join('roles as r', 'r.id', '=', 'pr.role_id')->where('r.school_id', $school->id)
            ->whereIn('p.name', array_keys(PhaseNinePermissions::CAPABILITIES))->get(['r.slug', 'p.name']);
        $this->assertCount(count(PhaseNinePermissions::CAPABILITIES), $rows);
        $this->assertSame([Role::ADMINISTRATOR], $rows->pluck('slug')->unique()->values()->all());
    }
}
