<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseFourIntegrationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->school->users()->create([
            'email' => 'finance-boundary@example.test', 'name' => 'Fixture administrator',
            'password' => 'Synthetic boundary passphrase!', 'is_active' => true,
        ])->refresh();
        $this->admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $this->travelTo(now()->setDate(2025, 10, 20)->setTime(12, 0));
    }

    public function test_combined_academic_and_admissions_guards_survive_and_cutoff_billing_keeps_old_placement(): void
    {
        $this->signIn($this->admin);
        [$year, $one, $two] = $this->catalog();
        $a = $this->postJson('/api/v1/students', ['name' => 'Fixture learner', 'date_of_birth' => '2015-01-15'])
            ->assertCreated()->json('data.id');
        $posted = $this->postJson("/api/v1/students/{$a}/enrollments", $one + ['starts_on' => '2025-08-05'])
            ->assertCreated()->json('data.enrollments.0');
        $enrollment = $posted['id'];
        $first = $posted['placements'][0]['id'];

        $scheduled = $this->postJson('/api/v1/students', ['name' => 'Fixture future learner', 'date_of_birth' => '2016-07-28'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/students/{$scheduled}/enrollments", $two + ['starts_on' => '2026-07-15'])->assertCreated();
        // The term ends in January, so only Phase 3's placement check blocks this July shrink.
        $this->patchJson("/api/v1/academics/years/{$year}", ['ends_on' => '2026-07-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        // Phase 2's academic status search and final active term guard stay intact.
        $this->getJson('/api/v1/academics/classes?q=beta&status=active')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', 'BETA');
        $term = DB::table('academic_terms')->where('year_id', $year)->value('id');
        $this->patchJson("/api/v1/academics/terms/{$term}", ['is_active' => false])->assertConflict();

        $section = $one['section_id'];
        $this->patchJson("/api/v1/academics/sections/{$section}", ['is_active' => false])->assertOk();
        $this->getJson("/api/v1/students/{$a}")->assertOk()->assertJsonPath('data.current_placement.section_id', $section);
        $secondStudent = $this->postJson('/api/v1/students', ['name' => 'Fixture not placed', 'date_of_birth' => '2015-02-20'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/students/{$secondStudent}/enrollments", $one + ['starts_on' => '2025-09-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('section_id');

        $head = $this->postJson('/api/v1/fee-heads', ['code' => 'TUIT', 'name' => 'Fixture tuition'])
            ->assertCreated()->json('data.id');
        foreach ([$one['year_class_id'] => 300000, $two['year_class_id'] => 340000] as $offering => $price) {
            $this->postJson('/api/v1/fee-structures', [
                'year_id' => $year, 'year_class_id' => $offering, 'name' => 'Recurring fixture',
                'starts_on' => '2025-08-01', 'items' => [['fee_head_id' => $head, 'amount_paisa' => $price]], 'late_fee_paisa' => 0,
            ])->assertCreated();
        }

        $september = ['year_id' => $year, 'month' => '2025-09', 'cutoff_on' => '2025-09-01', 'due_on' => '2025-09-20'];
        $preview = $this->postJson('/api/v1/fee-invoices/generate', $september + ['mode' => 'preview'])
            ->assertSuccessful()->assertJsonPath('data.eligible_count', 1)->assertJsonPath('data.total_paisa', 300000)->json('data.preview_token');
        $this->assertDatabaseCount('fee_invoices', 0);
        $this->postJson('/api/v1/fee-invoices/generate', $september + ['mode' => 'issue', 'preview_token' => $preview])
            ->assertSuccessful();
        $this->postJson("/api/v1/students/{$a}/transfers", [
            'enrollment_id' => $enrollment, 'from_placement_id' => $first,
            'year_class_id' => $two['year_class_id'], 'section_id' => $two['section_id'],
            'starts_on' => '2025-09-15', 'reason' => 'Fictional timetable change',
        ])->assertOk()->assertJsonPath('data.enrollments.0.placements.0.ends_on', '2025-09-15');
        $this->postJson('/api/v1/fee-invoices/generate', $september + ['mode' => 'issue'])->assertSuccessful();
        $this->assertDatabaseCount('fee_invoices', 1);
        $this->assertDatabaseHas('fee_invoices', ['enrollment_id' => $enrollment, 'month' => '2025-09',
            'year_class_id' => $one['year_class_id'], 'section_id' => $section, 'issued_paisa' => 300000]);

        $october = ['year_id' => $year, 'month' => '2025-10', 'cutoff_on' => '2025-10-01', 'due_on' => '2025-10-20'];
        $token = $this->postJson('/api/v1/fee-invoices/generate', $october + ['mode' => 'preview'])
            ->assertSuccessful()->assertJsonPath('data.total_paisa', 340000)->json('data.preview_token');
        $this->postJson('/api/v1/fee-invoices/generate', $october + ['mode' => 'issue', 'preview_token' => $token])->assertSuccessful();
        $this->assertDatabaseCount('fee_invoices', 2);
        $this->assertDatabaseHas('fee_invoices', ['enrollment_id' => $enrollment, 'month' => '2025-10',
            'year_class_id' => $two['year_class_id'], 'issued_paisa' => 340000]);
    }

    public function test_finance_picker_is_minimal_and_school_scoped_without_student_directory_grant(): void
    {
        $this->getJson('/api/v1/fees/options')->assertUnauthorized();
        $this->signIn($this->admin);
        [$year, $one] = $this->catalog();
        $student = $this->postJson('/api/v1/students', [
            'name' => 'Fixture for finance lookup', 'date_of_birth' => '2014-02-02', 'email' => 'private-fixture@example.test',
        ])->assertCreated()->json('data.id');
        $foreign = School::query()->create(['code' => 'scope-finance-other', 'name' => 'Synthetic outside school']);
        $foreignYear = DB::table('academic_years')->insertGetId(['school_id' => $foreign->id, 'code' => 'OTHER',
            'name' => 'Outside fixture year', 'starts_on' => '2025-08-01', 'ends_on' => '2026-08-01']);
        $this->postJson("/api/v1/students/{$student}/enrollments", $one + ['starts_on' => '2025-08-05'])->assertCreated();

        $viewer = $this->school->users()->create([
            'email' => 'lookup-only@example.test', 'name' => 'Fixture finance viewer',
            'password' => 'Synthetic viewer passphrase!', 'is_active' => true,
        ])->refresh();
        $this->signIn($viewer);
        $this->getJson('/api/v1/fees/options')->assertForbidden();

        $role = $this->school->roles()->create(['slug' => 'finance-lookup-fixture', 'name' => 'Finance view fixture']);
        $role->permissions()->attach(Permission::query()->where('name', 'fees.view')->value('id'));
        $viewer->roles()->attach($role);
        $this->signIn($viewer);
        $this->getJson('/api/v1/students')->assertForbidden();
        $this->getJson('/api/v1/fees/options?year_id='.$foreignYear)->assertNotFound();
        $options = $this->getJson("/api/v1/fees/options?year_id={$year}&student_id={$student}")->assertOk()
            ->assertJsonPath('data.students.0.id', $student)->assertJsonMissingPath('data.students.0.email')
            ->assertJsonMissingPath('data.students.0.date_of_birth')->assertJsonPath('data.enrollments.0.year_id', $year)
            ->assertJsonPath('data.currency', 'PKR');
        $this->assertStringContainsString('no-store', (string) $options->headers->get('Cache-Control'));
        $this->postJson('/api/v1/fee-heads', ['code' => 'X', 'name' => 'On purpose denied'])->assertForbidden();
    }

    private function signIn(User $actor): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor->refresh(), 'web');
    }

    private function catalog(): array
    {
        $academic = app(AcademicCatalog::class);
        $create = fn (AcademicResource $resource, array $fields) => $academic->save($this->admin, $resource, null, $fields)['id'];
        $year = $create(AcademicResource::Years, ['code' => 'F25', 'name' => 'Fixture year 2025',
            'starts_on' => '2025-08-01', 'ends_on' => '2026-08-01']);
        $create(AcademicResource::Terms, ['year_id' => $year, 'code' => 'T1', 'name' => 'First term',
            'starts_on' => '2025-08-01', 'ends_on' => '2026-01-01']);
        $scope = function (string $code) use ($create, $year): array {
            $class = $create(AcademicResource::Classes, ['code' => $code, 'name' => 'Fixture '.$code]);
            $offering = $create(AcademicResource::YearClasses, ['year_id' => $year, 'class_id' => $class]);
            $section = $create(AcademicResource::Sections, ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'S', 'name' => 'Fixture '.$code.' section']);

            return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section];
        };
        $one = $scope('ALPHA');
        $two = $scope('BETA');
        $academic->activate($this->admin, $year, null);

        return [$year, $one, $two];
    }
}
