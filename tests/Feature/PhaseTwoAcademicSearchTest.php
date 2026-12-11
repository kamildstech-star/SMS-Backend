<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTwoAcademicSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $school = AccessCatalog::initialize();
        $admin = $school->users()->create([
            'name' => 'Synthetic Administrator',
            'email' => 'audit-search@example.test',
            'password' => 'Synthetic fixture 123!',
            'is_active' => true,
        ]);
        $admin->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
        $admin->refresh();
        $this->actingAs($admin, 'web')->withHeader('Origin', 'http://127.0.0.1:5173')
            ->withSession([Sessions::EPOCH_KEY => $admin->session_epoch]);
    }

    public function test_search_applies_before_pagination_and_preserves_literal_wildcards_and_school_scope(): void
    {
        for ($i = 1; $i <= 17; $i++) {
            $this->postJson('/api/v1/academics/classes', ['code' => 'FILL'.$i, 'name' => 'Filler '.$i])->assertCreated();
        }
        $this->postJson('/api/v1/academics/classes', ['code' => 'A1X17', 'name' => 'Retired 100X', 'is_active' => false])->assertCreated();
        $active = $this->postJson('/api/v1/academics/classes', ['code' => 'A1_17', 'name' => 'Current 100%'])->assertCreated()->json('data.id');
        $inactive = $this->postJson('/api/v1/academics/classes', ['code' => 'B1_17', 'name' => 'Retired 100%', 'is_active' => false])->assertCreated()->json('data.id');

        $other = School::query()->create(['code' => 'second-school', 'name' => 'Unrelated School']);
        DB::table('classes')->insert(['school_id' => $other->id, 'code' => 'A1_17', 'name' => 'Other-School 100%', 'is_active' => true]);

        $this->getJson('/api/v1/academics/classes?per_page=15')
            ->assertOk()->assertJsonPath('meta.total', 20)->assertJsonMissing(['id' => $active]);
        $found = $this->getJson('/api/v1/academics/classes?q=a1_17&status=active&per_page=1');
        $found->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $active);
        $this->getJson('/api/v1/classes?q=100%25&status=inactive')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $inactive);
        $this->getJson('/api/v1/academics/classes?status=current')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/v1/academics/years?status=active')->assertUnprocessable()->assertJsonValidationErrors('status');
    }
}
