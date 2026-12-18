<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\SchoolOperations\PhaseTenPermissions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseTenAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_sensitive_discipline_permissions_are_explicit_and_do_not_leak_by_role_or_reseed(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $school = AccessCatalog::initialize();
        $admin = $school->users()->create(['name' => 'Fictional administrator', 'email' => 'admin@operations.example.test',
            'password' => 'Synthetic fixture strong password!', 'is_active' => true]);
        $admin->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $librarian = $school->users()->create(['name' => 'Fictional librarian', 'email' => 'librarian@operations.example.test',
            'password' => 'Synthetic fixture strong password!', 'is_active' => true]);
        $librarian->roles()->attach($school->roles()->where('slug', 'librarian')->value('id'));

        foreach (PhaseTenPermissions::EXPLICIT_ONLY as $permission) {
            $this->assertDatabaseHas('permissions', ['name' => $permission]);
            $this->assertNotContains($permission, $admin->fresh()->permissionNames());
            $this->assertNotContains($permission, $librarian->fresh()->permissionNames());
        }
        $this->assertContains('library.view', $admin->fresh()->permissionNames());
        $this->assertNotContains('library.view', $librarian->fresh()->permissionNames());

        $this->loginAs($admin);
        $endpoint = '/api/v1/operations/discipline';
        $this->getJson($endpoint)->assertForbidden();
        $role = $school->roles()->create(['name' => 'Fictional discipline reviewer', 'slug' => 'synthetic-discipline-reviewer']);
        $role->permissions()->attach(Permission::query()->where('name', 'operations.discipline.view')->value('id'));
        $admin->roles()->attach($role);
        AccessCatalog::initialize();

        $this->loginAs($admin);
        $this->getJson($endpoint)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNotContains('operations.discipline.manage', $admin->fresh()->permissionNames());
        $this->loginAs($librarian);
        $this->getJson($endpoint)->assertForbidden();
    }

    private function loginAs(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->fresh()->session_epoch])->actingAs($user->fresh(), 'web');
    }
}
