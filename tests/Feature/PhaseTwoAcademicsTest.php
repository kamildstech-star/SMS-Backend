<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTwoAcademicsTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/academics';

    private School $school;

    private User $admin;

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
        $this->admin = $this->makeUser('admin');
        $this->admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
    }

    public function test_complete_configuration_with_staff_without_a_login_and_protected_details(): void
    {
        $this->acting($this->admin);
        $year = $this->year(2027);
        $scale = $this->grade();
        $setup = $this->setupYear($year, 2027, $scale);
        $subject = $this->created('subjects', ['code' => 'math', 'name' => 'Mathematics']);
        $subjectLink = $this->created('class-subjects', [
            'year_id' => $year, 'year_class_id' => $setup['annual'], 'subject_id' => $subject,
        ]);
        $staff = $this->created('staff', ['employee_no' => 'T001', 'name' => 'Fictional Teacher']);
        $assign = [
            'year_id' => $year, 'year_class_id' => $setup['annual'], 'section_id' => $setup['section'],
            'role' => 'subject', 'class_subject_id' => $subjectLink, 'staff_id' => $staff, 'starts_on' => '2027-08-06',
        ];
        $assignment = $this->created('teacher-assignments', $assign);
        $this->getJson("/api/v1/teacher-assignments/{$assignment}")->assertOk()
            ->assertJsonPath('data.class_subject_id', $subjectLink)->assertJsonPath('data.ends_on', null)
            ->assertJsonMissingPath('data.school_id')->assertJsonMissingPath('data.subject_context');
        $this->getJson(self::ROOT."/staff/{$staff}")->assertOk()->assertJsonPath('data.user_id', null);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('grading_bands', ['grading_scale_id' => $scale, 'name' => 'A']);
        $calendar = $this->postJson('/api/v1/academic-calendar', [
            'year_id' => $year, 'name' => 'Fictional event', 'kind' => 'event', 'starts_on' => '2028-01-09', 'ends_on' => '2028-01-10',
        ])->assertCreated()->json('data.id');
        $this->getJson(self::ROOT."/holidays?year_id={$year}&per_page=1")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $calendar)->assertJsonPath('data.0.is_active', true);
        $this->patchJson(self::ROOT."/holidays/{$calendar}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson(self::ROOT."/teacher-assignments/{$assignment}", ['ends_on' => '2028-01-12'])->assertOk()
            ->assertJsonPath('data.ends_on', '2028-01-12');
        $this->deleteJson(self::ROOT."/teacher-assignments/{$assignment}")->assertMethodNotAllowed();
        $this->assertDatabaseHas('teacher_assignments', ['id' => $assignment, 'staff_id' => $staff, 'is_active' => true]);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'teacher_assignments', 'subject_id' => $assignment, 'action' => 'academics.updated']);
        $context = (string) DB::table('audit_logs')->where('subject_type', 'staff')->value('context');
        $this->assertStringNotContainsString('Fictional Teacher', $context);
    }

    public function test_current_year_is_explicit_stale_transition_is_rejected_and_closed_history_is_read_only(): void
    {
        $this->acting($this->admin);
        $first = $this->year(2027);
        $second = $this->year(2028);
        $third = $this->year(2029);
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('data.current_year_id', null);
        $this->postJson(self::ROOT."/years/{$first}/activate", ['expected_current_year_id' => null])->assertConflict();
        $this->assertDatabaseCount('active_academic_years', 0);
        $config = $this->setupYear($first, 2027);
        $this->postJson("/api/v1/academic-years/{$first}/activate", ['expected_current_year_id' => null])->assertOk()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.is_current', true);
        $this->setupYear($second, 2028, class: $config['class']);
        $this->setupYear($third, 2029, class: $config['class']);
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('data.current_year_id', $first);
        $this->getJson(self::ROOT."/years/{$second}")->assertOk()->assertJsonPath('data.status', 'planned')
            ->assertJsonPath('data.is_current', false);
        $this->postJson(self::ROOT."/years/{$first}/close")->assertConflict();
        $this->postJson(self::ROOT."/years/{$second}/activate", [])->assertUnprocessable()->assertJsonValidationErrors('expected_current_year_id');
        $this->postJson(self::ROOT."/years/{$second}/activate", ['expected_current_year_id' => $first])->assertOk()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.is_current', true);
        $this->postJson(self::ROOT."/years/{$third}/activate", ['expected_current_year_id' => $first])->assertConflict();
        $this->postJson(self::ROOT."/years/{$second}/activate", ['expected_current_year_id' => $first])->assertOk();
        $this->assertDatabaseCount('active_academic_years', 1);
        $this->assertDatabaseHas('active_academic_years', ['school_id' => $this->school->id, 'year_id' => $second]);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'academics.year_activated')->count());
        $this->assertSame('open', DB::table('academic_years')->where('id', $first)->value('status'));
        $this->patchJson(self::ROOT."/sections/{$config['section']}", ['capacity' => 21])
            ->assertOk()->assertJsonPath('data.year_id', $first)->assertJsonPath('data.capacity', 21);
        $this->postJson("/api/v1/academic-years/{$first}/close")->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.is_current', false);
        $this->postJson(self::ROOT."/years/{$first}/close")->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'academics.year_closed')->count());
        $this->getJson("/api/v1/sections?year_id={$first}")->assertOk()->assertJsonPath('data.0.id', $config['section'])
            ->assertJsonPath('data.0.capacity', 21);
        $this->postJson(self::ROOT."/years/{$first}/activate", ['expected_current_year_id' => $second])->assertConflict();
        $this->patchJson(self::ROOT."/years/{$first}", ['name' => 'Forbidden rewrite'])->assertConflict();
        $this->patchJson(self::ROOT."/sections/{$config['section']}", ['capacity' => 22])->assertConflict();
        $this->postJson(self::ROOT.'/holidays', [
            'year_id' => $first, 'name' => 'Closed event', 'kind' => 'event', 'starts_on' => '2027-09-10', 'ends_on' => '2027-09-11',
        ])->assertConflict();
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('data.current_year_id', $second);
    }

    public function test_read_manage_and_admin_lifecycle_are_distinct_permissions(): void
    {
        $this->getJson(self::ROOT)->assertUnauthorized();
        $this->postJson('/api/v1/academic-years', [])->assertUnauthorized();
        $this->acting($this->admin);
        $year = $this->year(2027);
        $this->postJson('/logout')->assertNoContent();
        $this->signIn($this->makeUser('no-grants'));
        $this->getJson(self::ROOT.'/years?per_page=invalid')->assertForbidden();
        $this->getJson('/api/v1/academic-years')->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->signIn($this->withPermissions('reading', [AcademicCatalog::VIEW]));
        $this->getJson('/api/v1/academic-years')->assertOk()->assertJsonPath('data.0.id', $year);
        $this->getJson(self::ROOT.'/staff-account-options')->assertForbidden();
        $this->postJson(self::ROOT.'/subjects', ['code' => 'SCI', 'name' => 'Science'])->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->signIn($this->withPermissions('configures', [
            AcademicCatalog::VIEW, AcademicCatalog::MANAGE, AcademicCatalog::ACTIVATE, AcademicCatalog::CLOSE,
        ]));
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.is_school_admin', false);
        $this->postJson(self::ROOT.'/subjects', ['code' => 'SCI', 'name' => 'Science'])->assertCreated();
        $this->postJson("/api/v1/academic-years/{$year}/activate", ['expected_current_year_id' => null])->assertForbidden();
        $this->postJson(self::ROOT."/years/{$year}/close")->assertForbidden();
        $this->assertDatabaseCount('active_academic_years', 0);
    }

    public function test_dates_codes_and_identity_are_validated_within_academic_scope(): void
    {
        $this->acting($this->admin);
        $first = $this->year(2027);
        $next = $this->year(2028);
        $this->postJson(self::ROOT.'/years', [
            'code' => 'OVERLAP', 'name' => 'Overlap', 'starts_on' => '2027-08-30', 'ends_on' => '2028-08-30',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $config = $this->setupYear($first, 2027);
        $this->postJson(self::ROOT.'/sections', [
            'year_id' => $first, 'year_class_id' => $config['annual'], 'code' => ' a ', 'name' => 'Duplicate',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(self::ROOT.'/sections', [
            'year_id' => $next, 'year_class_id' => $config['annual'], 'code' => 'B', 'name' => 'Cross-year scope',
        ])->assertUnprocessable()->assertJsonValidationErrors('year_class_id');
        $this->postJson(self::ROOT.'/terms', [
            'year_id' => $first, 'code' => 'TERM2', 'name' => 'Term 2 overlap', 'starts_on' => '2028-01-01', 'ends_on' => '2028-06-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->patchJson(self::ROOT."/years/{$first}", ['ends_on' => '2027-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->patchJson(self::ROOT."/sections/{$config['section']}", ['year_id' => $next])
            ->assertUnprocessable()->assertJsonValidationErrors('year_id');
        $this->patchJson(self::ROOT."/classes/{$config['class']}", ['name' => 'Rename across years'])->assertConflict();
        $this->patchJson(self::ROOT."/years/{$first}", ['status' => 'open'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson(self::ROOT.'/years?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->assertDatabaseCount('sections', 1);
    }

    public function test_assignments_check_same_section_eligibility_subject_and_overlaps(): void
    {
        $this->acting($this->admin);
        $first = $this->year(2027);
        $next = $this->year(2028);
        $a = $this->setupYear($first, 2027);
        $b = $this->setupYear($next, 2028, class: $a['class']);
        $staff = $this->created('staff', ['employee_no' => 'T001', 'name' => 'Fictional Teacher']);
        $notTeacher = $this->created('staff', ['employee_no' => 'N002', 'name' => 'Fictional Staff', 'is_teaching_eligible' => false]);
        $assignment = [
            'year_id' => $first, 'year_class_id' => $a['annual'], 'section_id' => $a['section'], 'staff_id' => $staff,
            'role' => 'homeroom', 'starts_on' => '2027-08-05', 'ends_on' => '2028-02-01',
        ];
        $existing = $this->created('teacher-assignments', $assignment);
        $this->postJson(self::ROOT.'/teacher-assignments', array_replace($assignment, ['section_id' => $b['section']]))
            ->assertUnprocessable()->assertJsonValidationErrors('section_id');
        $this->postJson(self::ROOT.'/teacher-assignments', array_replace($assignment, ['staff_id' => $notTeacher]))
            ->assertUnprocessable()->assertJsonValidationErrors('staff_id');
        $this->postJson(self::ROOT.'/teacher-assignments', array_replace($assignment, ['role' => 'subject', 'starts_on' => '2027-08-06']))
            ->assertUnprocessable()->assertJsonValidationErrors('class_subject_id');
        $this->postJson(self::ROOT.'/teacher-assignments', array_replace($assignment, ['starts_on' => '2028-01-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->postJson(self::ROOT.'/teacher-assignments', array_replace($assignment, ['starts_on' => '2028-02-01', 'ends_on' => null]))
            ->assertCreated();
        $this->patchJson(self::ROOT."/teacher-assignments/{$existing}", ['is_active' => false])->assertOk();
        $this->assertDatabaseCount('teacher_assignments', 2);
    }

    public function test_model_scope_is_enforced_through_api_and_database_keys(): void
    {
        $this->acting($this->admin);
        $first = $this->year(2027);
        $this->setupYear($first, 2027);
        $foreign = School::query()->create(['code' => 'isolated-test-school', 'name' => 'Fictional other school']);
        $foreignYear = DB::table('academic_years')->insertGetId([
            'school_id' => $foreign->id, 'code' => 'Y2027', 'name' => 'Foreign year',
            'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01',
        ]);
        $foreignUser = $foreign->users()->create(['name' => 'Foreign account', 'email' => 'external-fixture@example.test', 'password' => 'Synthetic fixture 123!']);
        $this->getJson(self::ROOT."/years/{$foreignYear}")->assertNotFound();
        $this->getJson(self::ROOT."/terms?year_id={$foreignYear}")->assertNotFound();
        $this->patchJson(self::ROOT."/years/{$foreignYear}", ['name' => 'Outside school'])->assertNotFound();
        $this->postJson(self::ROOT.'/staff', ['employee_no' => 'E001', 'name' => 'Outside linkage', 'user_id' => $foreignUser->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->getJson(self::ROOT.'/staff-account-options')->assertOk()->assertJsonMissing(['id' => $foreignUser->id]);
        $this->assertDbRejects(fn () => DB::table('active_academic_years')->insert(['school_id' => $this->school->id, 'year_id' => $foreignYear]));
        $this->assertDbRejects(fn () => DB::table('staff')->insert([
            'school_id' => $this->school->id, 'employee_no' => 'FOREIGN', 'name' => 'Foreign account', 'user_id' => $foreignUser->id,
        ]));
        $this->assertDatabaseCount('active_academic_years', 0);
        $this->assertDatabaseCount('staff', 0);
    }

    public function test_grade_bands_are_exact_contiguous_versioned_and_immutable(): void
    {
        $this->acting($this->admin);
        $grade = $this->grade();
        $response = $this->getJson(self::ROOT."/grading-scales/{$grade}")->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.bands.0.min_score', '0.00')
            ->assertJsonPath('data.bands.1.min_score', '60.25')->assertJsonPath('data.bands.1.max_score', '100.00');
        $bands = $response->json('data.bands');
        $bands[1]['min_score'] = '60.26';
        $this->postJson(self::ROOT.'/grading-scales', ['code' => 'STD', 'name' => 'Gap', 'bands' => $bands])
            ->assertUnprocessable()->assertJsonValidationErrors('bands.1.min_score');
        $this->patchJson(self::ROOT."/grading-scales/{$grade}", ['bands' => $bands])->assertUnprocessable();
        $this->assertDatabaseCount('grading_scales', 1);
        $this->assertDatabaseCount('grading_bands', 2);
        $bands[1]['min_score'] = '60.25';
        $this->postJson(self::ROOT.'/grading-scales', ['code' => 'STD', 'name' => 'Revised', 'bands' => $bands])
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->patchJson(self::ROOT."/grading-scales/{$grade}", ['is_active' => false])->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.version', 1);
        $this->assertDatabaseCount('grading_bands', 4);
    }

    public function test_optional_account_options_redact_fields_and_prevent_duplicate_or_inactive_links(): void
    {
        $this->acting($this->admin);
        $available = $this->makeUser('available');
        $inactive = $this->makeUser('inactive', false);
        $staff = $this->created('staff', ['employee_no' => 'T001', 'name' => 'Fictional teacher', 'user_id' => $available->id]);
        $this->postJson(self::ROOT.'/staff', ['employee_no' => 'T002', 'name' => 'Duplicated', 'user_id' => $available->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson(self::ROOT.'/staff', ['employee_no' => 'T002', 'name' => 'Inactive', 'user_id' => $inactive->id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $available->update(['is_active' => false]);
        $this->getJson(self::ROOT.'/staff-account-options')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertExactJson(['data' => [['id' => $this->admin->id, 'name' => $this->admin->name]],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 30, 'total' => 1]]);
        $this->getJson(self::ROOT."/staff-account-options?staff_id={$staff}")->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $available->id, 'name' => $available->name])->assertJsonMissingPath('data.0.email');
        $this->patchJson(self::ROOT."/staff/{$staff}", ['user_id' => $available->id])->assertOk()
            ->assertJsonPath('data.user_id', $available->id);
        $this->patchJson(self::ROOT."/staff/{$staff}", ['user_id' => null])->assertOk()->assertJsonPath('data.user_id', null);
    }

    private function assertDbRejects(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to reject the invalid row.');
        } catch (QueryException $error) {
            $this->assertSame('23000', $error->errorInfo[0] ?? null);
        }
    }

    private function grade(): int
    {
        return $this->created('grading-scales', ['code' => 'STD', 'name' => 'Standard', 'bands' => [
            ['name' => 'B', 'min_score' => 0, 'max_score' => '60.25'],
            ['name' => 'A', 'min_score' => '60.25', 'max_score' => 100],
        ]]);
    }

    private function setupYear(int $year, int $starts, ?int $scale = null, ?int $class = null): array
    {
        $this->created('terms', [
            'year_id' => $year, 'code' => 'T1', 'name' => 'Term 1',
            'starts_on' => "{$starts}-08-01", 'ends_on' => ($starts + 1).'-02-01',
        ]);
        $class ??= $this->created('classes', ['code' => 'G4', 'name' => 'Class 4']);
        $annual = $this->created('year-classes', ['year_id' => $year, 'class_id' => $class, 'grading_scale_id' => $scale]);
        $section = $this->created('sections', ['year_id' => $year, 'year_class_id' => $annual, 'code' => 'A', 'name' => 'Section A']);

        return ['class' => $class, 'annual' => $annual, 'section' => $section];
    }

    private function year(int $starts): int
    {
        return $this->created('years', [
            'code' => "Y{$starts}", 'name' => "{$starts} session", 'starts_on' => "{$starts}-08-01", 'ends_on' => ($starts + 1).'-08-01',
        ]);
    }

    private function created(string $resource, array $input): int
    {
        return $this->postJson(self::ROOT."/{$resource}", $input)->assertCreated()->json('data.id');
    }

    private function makeUser(string $prefix, bool $active = true): User
    {
        return $this->school->users()->create([
            'name' => 'Fictional '.$prefix, 'email' => $prefix.'@example.test', 'password' => 'Synthetic fixture 123!', 'is_active' => $active,
        ]);
    }

    private function withPermissions(string $prefix, array $permissions): User
    {
        $user = $this->makeUser($prefix);
        $role = $this->school->roles()->create(['name' => $prefix, 'slug' => $prefix, 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        $user->roles()->attach($role);

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->postJson('/login', ['email' => $user->email, 'password' => 'Synthetic fixture 123!'])->assertNoContent();
    }

    private function acting(User $user): void
    {
        $fresh = $user->fresh();
        $this->actingAs($fresh, 'web')->withSession([Sessions::EPOCH_KEY => $fresh->session_epoch]);
    }
}
