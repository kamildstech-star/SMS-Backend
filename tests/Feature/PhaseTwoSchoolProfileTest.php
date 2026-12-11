<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseTwoSchoolProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Synthetic school account 2028!';

    public function test_optional_office_profile_is_validated_clearable_and_not_copied_to_audit(): void
    {
        $school = AccessCatalog::initialize();
        $user = $school->users()->create([
            'name' => 'Synthetic Admin',
            'email' => 'admin@school-profile.example.test',
            'password' => self::PASSWORD,
            'is_active' => true,
        ]);
        $user->roles()->attach($school->roles()->where('slug', 'school-admin')->value('id'));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->getJson('/api/v1/settings')->assertUnauthorized();
        $this->postJson('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertNoContent();

        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.office_email', null);
        $this->patchJson('/api/v1/settings', [
            'office_email' => 'office@school-profile.example.test',
            'office_phone' => '+92 41 555-0108',
            'office_address' => 'Fictional Avenue, 1',
        ])->assertOk()->assertJsonPath('data.office_phone', '+92 41 555-0108');

        $this->patchJson('/api/v1/settings', ['office_phone' => 'call-me'])
            ->assertUnprocessable()->assertJsonValidationErrors('office_phone');
        $this->patchJson('/api/v1/settings', ['office_email' => 'not-an-email'])
            ->assertUnprocessable()->assertJsonValidationErrors('office_email');
        $this->getJson('/api/v1/settings')->assertOk()
            ->assertJsonPath('data.office_address', 'Fictional Avenue, 1')
            ->assertJsonPath('data.office_email', 'office@school-profile.example.test');
        $this->patchJson('/api/v1/settings', ['office_email' => ''])
            ->assertOk()->assertJsonPath('data.office_email', null)->assertJsonPath('data.timezone', 'Asia/Karachi');

        $audit = $school->getConnection()->table('audit_logs')->where('action', 'settings.updated')->get()->toJson();
        $this->assertStringContainsString('office_email', $audit);
        $this->assertStringNotContainsString('office@school-profile.example.test', $audit);
        $this->assertStringNotContainsString('Fictional Avenue', $audit);
    }
}
