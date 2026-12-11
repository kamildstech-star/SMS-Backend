<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

final class PhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_PASSWORD = 'Fictional Test 123!';

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
    }

    public function test_foundation_seeding_is_idempotent_and_creates_no_default_accounts(): void
    {
        $this->seed();
        $this->seed();
        $this->assertDatabaseCount('schools', 1);
        $this->assertDatabaseCount('school_settings', 1);
        $this->assertDatabaseCount('roles', 10);
        $this->assertDatabaseCount('permissions', count(AccessCatalog::CAPABILITIES));
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('school_settings', ['timezone' => 'Asia/Karachi', 'currency' => 'PKR']);

        $this->artisan('sms:make-admin')
            ->expectsQuestion('Name', 'Synthetic Admin')
            ->expectsQuestion('Email', 'bootstrap@example.test')
            ->expectsQuestion('Password (at least 12 characters)', self::TEST_PASSWORD)
            ->expectsQuestion('Repeat password', self::TEST_PASSWORD)->assertSuccessful();
        $admin = User::query()->where('email', 'bootstrap@example.test')->firstOrFail();
        $this->assertTrue($admin->isSchoolAdmin());
        $this->assertTrue(Hash::check(self::TEST_PASSWORD, $admin->password));
        $this->artisan('sms:make-admin')->assertFailed();
    }

    public function test_sanctum_login_profile_and_logout_use_a_session(): void
    {
        $user = $this->user('viewer@example.test');
        $guest = $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertNotEmpty($guest->headers->get('X-Request-ID'));
        $this->assertStringContainsString('no-store', $guest->headers->get('Cache-Control'));
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
        $this->postJson('/login', ['email' => ' VIEWER@EXAMPLE.TEST ', 'password' => self::TEST_PASSWORD])
            ->assertNoContent()->assertSessionHas(Sessions::EPOCH_KEY, 1);
        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.id', $user->id)->assertJsonPath('data.permissions', [])
            ->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.session_epoch');
        $this->patchJson('/api/v1/me', ['name' => 'Fictional Updated', 'is_active' => false])
            ->assertOk()->assertJsonPath('data.name', 'Fictional Updated')->assertJsonPath('data.is_active', true);
        $this->getJson('/api/v1/users')->assertForbidden();
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->getJson('/api/v1/settings')->assertForbidden();
        $this->postJson('/logout')->assertNoContent()->assertSessionMissing(Sessions::EPOCH_KEY);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_inactive_account_cannot_sign_in_and_login_is_rate_limited(): void
    {
        $this->user('inactive@example.test', [], false);
        $credentials = ['email' => 'inactive@example.test', 'password' => self::TEST_PASSWORD];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', $credentials)->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->postJson('/login', $credentials)->assertTooManyRequests();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_admin_creates_edits_and_filters_school_users_without_returning_credentials(): void
    {
        $this->signInAs($this->admin());
        $teacher = $this->school->roles()->where('slug', 'teacher')->firstOrFail();
        $response = $this->postJson('/api/v1/users', [
            'name' => 'Fictional_Staff', 'email' => ' StaFF@Example.Test ', 'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD, 'role_ids' => [$teacher->id],
        ])->assertCreated()->assertJsonPath('data.email', 'staff@example.test')
            ->assertJsonPath('data.is_active', true)->assertJsonPath('data.role_ids', [$teacher->id])
            ->assertJsonMissingPath('data.password');
        $id = $response->json('data.id');

        $this->postJson('/api/v1/users', [
            'name' => 'Duplicate', 'email' => 'staff@example.test', 'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->getJson('/api/v1/users?q='.rawurlencode('_').'&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->patchJson('/api/v1/users/'.$id, ['name' => 'Updated Staff'])
            ->assertOk()->assertJsonPath('data.role_ids', [$teacher->id]);
        $this->getJson('/api/v1/users/'.$id)->assertOk()->assertJsonPath('data.name', 'Updated Staff');
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.updated', 'subject_id' => $id]);
        $this->assertStringNotContainsString(self::TEST_PASSWORD, (string) DB::table('audit_logs')->where('action', 'user.updated')->value('context'));
    }

    public function test_school_scope_is_enforced_for_resources_and_role_assignment(): void
    {
        $actor = $this->admin();
        $otherSchool = School::query()->create(['code' => 'separate-fixture', 'name' => 'Separate Fixture']);
        $otherRole = $otherSchool->roles()->create(['name' => 'Private role', 'slug' => 'private-role', 'is_system' => false]);
        $other = $otherSchool->users()->create(['name' => 'Private account', 'email' => 'other@example.test', 'password' => self::TEST_PASSWORD]);
        $this->signInAs($actor);

        $this->getJson('/api/v1/users/'.$other->id)->assertNotFound();
        $this->patchJson('/api/v1/users/'.$other->id, ['name' => 'No'])->assertNotFound();
        $this->getJson('/api/v1/roles/'.$otherRole->id)->assertNotFound();
        $this->postJson('/api/v1/users', [
            'name' => 'Wrong School Role', 'email' => 'wrong@example.test', 'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD, 'role_ids' => [$otherRole->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('role_ids');
        $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_admin_can_create_roles_and_settings_with_protected_defaults(): void
    {
        $admin = $this->admin();
        $this->signInAs($admin);
        $permission = Permission::query()->where('name', 'users.view')->firstOrFail();
        $this->getJson('/api/v1/permissions')->assertOk()->assertJsonFragment(['name' => 'users.view']);
        $role = $this->postJson('/api/v1/roles', ['name' => 'Enrollment Helper', 'permission_ids' => [$permission->id]])
            ->assertCreated()->assertJsonPath('data.permission_ids', [$permission->id])->json('data.id');
        $this->patchJson('/api/v1/roles/'.$role, ['name' => 'Records Helper'])
            ->assertOk()->assertJsonPath('data.slug', 'enrollment-helper');
        $owner = $this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail();
        $this->patchJson('/api/v1/roles/'.$owner->id, ['permission_ids' => []])->assertConflict();
        $this->patchJson('/api/v1/users/'.$admin->id, ['is_active' => false])->assertConflict();
        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.currency', 'PKR');
        $this->patchJson('/api/v1/settings', ['timezone' => 'Invalid/Zone'])->assertUnprocessable();
        $this->patchJson('/api/v1/settings', [
            'school_name' => 'Fictional School', 'timezone' => 'UTC', 'currency' => 'PKR',
        ])->assertOk()->assertJsonPath('data.school_name', 'Fictional School')->assertJsonPath('data.timezone', 'UTC');
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    public function test_delegated_writer_can_only_assign_and_grant_within_own_access(): void
    {
        $grant = Permission::query()->whereIn('name', ['users.create', 'users.update', 'roles.create', 'roles.update'])->pluck('id')->all();
        $role = $this->school->roles()->create(['name' => 'Delegate', 'slug' => 'delegate', 'is_system' => false]);
        $role->permissions()->sync($grant);
        $delegate = $this->user('delegate@example.test', [$role->id]);
        $admin = $this->admin();
        $owner = $this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail();
        $unguarded = Permission::query()->where('name', 'settings.update')->firstOrFail();

        $this->signInAs($delegate);
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->getJson('/api/v1/roles?assignable=1')->assertOk()->assertJsonMissing(['slug' => Role::ADMINISTRATOR]);
        $this->patchJson('/api/v1/users/'.$admin->id, ['name' => 'No change'])->assertForbidden();
        $this->postJson('/api/v1/roles', ['name' => 'Outside access', 'permission_ids' => [$unguarded->id]])->assertForbidden();
        $this->postJson('/api/v1/users', [
            'name' => 'Wrong account', 'email' => 'denied@example.test', 'password' => self::TEST_PASSWORD,
            'password_confirmation' => self::TEST_PASSWORD, 'role_ids' => [$owner->id],
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'denied@example.test']);
    }

    public function test_account_disable_revokes_old_session_even_after_reactivation(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->user('temporary@example.test');
        $admin = $this->admin();
        $this->signInAs($admin);
        DB::table('sessions')->insert(['id' => 'fixture-old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $this->patchJson('/api/v1/users/'.$user->id, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseMissing('sessions', ['id' => 'fixture-old-session']);
        $this->patchJson('/api/v1/users/'.$user->id, ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
        $user->refresh();
        $this->assertSame(3, $user->session_epoch);
        $this->signInAs($user, 1);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_short_idle_timeout_rejects_an_expired_database_session(): void
    {
        config(['session.driver' => 'database', 'session.lifetime' => 1, 'session.encrypt' => false]);
        $user = $this->user('idle@example.test');
        $guardKey = Auth::guard('web')->getName();
        $id = str_repeat('f', 40);
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'payload' => base64_encode(serialize([$guardKey => $user->id, Sessions::EPOCH_KEY => $user->session_epoch])),
            'last_activity' => now()->subMinutes(3)->timestamp,
        ]);

        $this->withCookie(config('session.cookie'), $id)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_reset_link_has_generic_request_response_and_is_single_use(): void
    {
        Notification::fake();
        $user = $this->user('reset@example.test');
        $this->postJson('/forgot-password', ['email' => 'absent@example.test'])->assertNoContent();
        $this->postJson('/forgot-password', ['email' => $user->email])->assertNoContent();
        $notice = Notification::sent($user, ResetPassword::class)->sole();
        $this->assertStringStartsWith('http://127.0.0.1:5173/reset-password?token=', $notice->toMail($user)->actionUrl);
        $this->assertStringContainsString('&email=reset%40example.test', $notice->toMail($user)->actionUrl);
        $payload = ['email' => $user->email, 'token' => $notice->token,
            'password' => 'Correct Synthetic New 501#', 'password_confirmation' => 'Correct Synthetic New 501#',
        ];
        $this->postJson('/reset-password', $payload)->assertNoContent();
        $this->assertTrue(Hash::check('Correct Synthetic New 501#', $user->fresh()->password));
        $this->assertSame(2, $user->fresh()->session_epoch);
        $this->postJson('/reset-password', $payload)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_reset', 'subject_id' => $user->id]);
    }

    public function test_disabling_an_account_invalidates_an_already_issued_password_reset(): void
    {
        $actor = $this->admin();
        $user = $this->user('previous-reset@example.test');
        $token = Password::createToken($user);
        $this->signInAs($actor);
        $this->patchJson('/api/v1/users/'.$user->id, ['is_active' => false])->assertOk();
        $this->patchJson('/api/v1/users/'.$user->id, ['is_active' => true])->assertOk();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->postJson('/reset-password', [
            'email' => $user->email, 'token' => $token, 'password' => 'Fictional Not Accepted',
            'password_confirmation' => 'Fictional Not Accepted',
        ])->assertUnprocessable();
    }

    private function admin(): User
    {
        return $this->user('admin@example.test', $this->school->roles()->where('slug', Role::ADMINISTRATOR)->pluck('id')->all());
    }

    private function user(string $email, array $roles = [], bool $active = true): User
    {
        $user = $this->school->users()->create([
            'name' => 'Fictional User', 'email' => $email, 'password' => self::TEST_PASSWORD, 'is_active' => $active,
        ]);
        $user->roles()->sync($roles);

        return $user->fresh();
    }

    private function signInAs(User $user, ?int $epoch = null): void
    {
        $this->actingAs($user, 'web')->withSession([Sessions::EPOCH_KEY => $epoch ?? $user->session_epoch]);
    }
}
