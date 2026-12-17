<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Portal\PortalNotifications;
use App\Domain\Portal\PortalPermissions;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseEightNotificationTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
    }

    public function test_internal_notification_publishes_once_snapshots_templates_and_respects_preferences(): void
    {
        $this->sign($this->actor('office', Role::ADMINISTRATOR));
        $this->patchJson('/api/v1/portal-office/notification-templates/announcement.published', ['heading' => '{{title}}', 'body' => '{{unexpected}}'])->assertUnprocessable();
        $this->patchJson('/api/v1/portal-office/notification-templates/announcement.published', [
            'heading' => 'Office: {{title}}', 'body' => '{{body}}',
        ])->assertOk();
        $announcement = StudentData::insert('portal_announcements', $this->school->id, [
            'title' => 'Fictional field day', 'body' => 'Bring a water bottle.', 'audience' => 'staff',
            'section_id' => null, 'published_at' => now(),
            'created_by' => auth()->id(),
        ]);
        PortalNotifications::event($this->school->id, 'announcement.published', $announcement);
        PortalNotifications::event($this->school->id, 'announcement.published', $announcement);
        $this->assertDatabaseCount('portal_notification_events', 1);
        $this->getJson('/api/v1/portal/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson('/api/v1/portal-office/notification-templates/announcement.published', [
            'heading' => 'New label: {{title}}', 'body' => '{{body}}',
        ])->assertOk();
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->assertDatabaseCount('portal_notification_attempts', 1);
        $this->getJson('/api/v1/portal-office/notification-events')->assertOk()
            ->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.attempts', 1)->assertJsonPath('data.0.history.0.status', 'ready');
        $r = $this->getJson('/api/v1/portal/notifications')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.title', 'Office: Fictional field day')->assertJsonPath('data.0.read_at', null)->json('data.0.id');
        $this->postJson('/api/v1/portal/notifications/'.$r.'/read')->assertOk();
        $this->postJson('/api/v1/portal/notifications/'.$r.'/read')->assertOk();
        $this->assertDatabaseCount('portal_notification_reads', 1);
        $this->patchJson('/api/v1/portal/notification-preferences', ['in_app' => false])->assertOk()
            ->assertJsonPath('data.channels.email', 'disabled')->assertJsonPath('data.channels.sms', 'disabled')
            ->assertJsonPath('data.channels.messaging', 'disabled');
        $this->getJson('/api/v1/portal/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal/announcements')->assertOk()->assertJsonCount(1, 'data');
        $this->sign($this->actor('unlinked', 'parent'));
        $this->getJson('/api/v1/portal/notifications')->assertForbidden();
        $this->getJson('/api/v1/portal-office/notification-events')->assertForbidden();
    }

    public function test_missing_notice_is_blocked_and_family_role_cannot_acquire_staff_grants(): void
    {
        $this->sign($this->actor('review', Role::ADMINISTRATOR));
        PortalNotifications::event($this->school->id, 'announcement.published', 456);
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->getJson('/api/v1/portal-office/notification-events')->assertOk()->assertJsonPath('data.0.status', 'blocked')
            ->assertJsonPath('data.0.history.0.failure_code', 'source_unavailable');
        $parent = $this->school->roles()->where('slug', 'parent')->firstOrFail();
        $teacher = $this->school->roles()->where('slug', 'teacher')->firstOrFail();
        $view = Permission::query()->where('name', PortalPermissions::VIEW)->value('id');
        $staff = Permission::query()->where('name', 'users.view')->value('id');
        $this->patchJson('/api/v1/roles/'.$parent->id, ['permission_ids' => [$view, $staff]])->assertConflict();
        $this->patchJson('/api/v1/roles/'.$teacher->id, ['permission_ids' => [$view]])->assertConflict();
        $this->postJson('/api/v1/users', [
            'name' => 'Fictional invalid mixed role', 'email' => 'mixed-fixture@phase8.example.test',
            'password' => 'Fixture account passphrase only!', 'password_confirmation' => 'Fixture account passphrase only!',
            'role_ids' => [$parent->id, $teacher->id], 'is_active' => true,
        ])->assertConflict();
        $this->assertSame(['portal.view'], $parent->permissions()->pluck('name')->all());
        $this->assertDatabaseCount('portal_notification_attempts', 1);
        $this->assertSame('blocked', DB::table('portal_notification_events')->value('status'));
    }

    private function actor(string $name, string $slug): User
    {
        $user = $this->school->users()->create(['name' => 'Fictional '.$name,
            'email' => $name.'@phase8.example.test', 'password' => 'Fixture account passphrase only!', 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $slug)->firstOrFail());

        return $user;
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
