<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTwoAuditAcademicTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/academics';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $school = AccessCatalog::initialize();
        $actor = $school->users()->create([
            'name' => 'Synthetic registrar', 'email' => 'academic-audit@example.test',
            'password' => 'Synthetic fixture password 123!', 'is_active' => true,
        ])->refresh();
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
        $this->actingAs($actor, 'web')->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])
            ->withHeader('Origin', 'http://127.0.0.1:5173');
    }

    public function test_a_current_year_retains_an_active_term_and_usable_class_section(): void
    {
        $first = $this->configuration();
        $this->postJson(self::ROOT."/years/{$first['year']}/activate", ['expected_current_year_id' => null])->assertOk();

        foreach (['terms' => 'term', 'sections' => 'section'] as $resource => $key) {
            $this->patchJson(self::ROOT."/{$resource}/{$first[$key]}", ['is_active' => false])->assertConflict();
            $this->getJson(self::ROOT."/{$resource}/{$first[$key]}")->assertOk()->assertJsonPath('data.is_active', true);
        }
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'academics.updated')->count());
        $this->getJson(self::ROOT)->assertOk()->assertJsonPath('data.current_year_id', $first['year']);

        $replacementTerm = $this->create('terms', [
            'year_id' => $first['year'], 'code' => 'SECOND', 'name' => 'Second term',
            'starts_on' => '2028-02-01', 'ends_on' => '2028-08-01',
        ]);
        $replacementSection = $this->create('sections', [
            'year_id' => $first['year'], 'year_class_id' => $first['offering'],
            'code' => 'B', 'name' => 'Section B',
        ]);
        $this->patchJson(self::ROOT."/terms/{$first['term']}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/sections/{$first['section']}", ['is_active' => false])->assertOk();
        $this->getJson(self::ROOT."/terms/{$replacementTerm}")->assertOk()->assertJsonPath('data.is_active', true);
        $this->getJson(self::ROOT."/sections/{$replacementSection}")->assertOk()->assertJsonPath('data.is_active', true);

        $next = $this->configuration(2028, $first['class']);
        // A non-current year can be edited or retired without resetting the pointer.
        $this->postJson(self::ROOT."/years/{$next['year']}/activate", ['expected_current_year_id' => $first['year']])->assertOk();
        $this->patchJson(self::ROOT."/terms/{$replacementTerm}", ['is_active' => false])->assertOk();
        $this->postJson(self::ROOT."/years/{$first['year']}/close")->assertOk();
        $this->getJson(self::ROOT."/sections/{$replacementSection}")->assertOk()->assertJsonPath('data.year_id', $first['year']);
    }

    public function test_retiring_dependencies_does_not_lead_to_active_assignments_with_inactive_parents(): void
    {
        $config = $this->configuration();
        $subject = $this->create('subjects', ['code' => 'MAT', 'name' => 'Mathematics']);
        $scope = ['year_id' => $config['year'], 'year_class_id' => $config['offering']];
        $link = $this->create('class-subjects', $scope + ['subject_id' => $subject]);
        $staff = $this->create('staff', ['employee_no' => 'T001', 'name' => 'Synthetic teacher']);
        $assignment = $this->create('teacher-assignments', $scope + [
            'section_id' => $config['section'], 'staff_id' => $staff, 'class_subject_id' => $link,
            'role' => 'subject', 'starts_on' => '2027-08-01',
        ]);

        $changes = [
            ['classes', $config['class'], ['is_active' => false]],
            ['subjects', $subject, ['is_active' => false]],
            ['year-classes', $config['offering'], ['is_active' => false]],
            ['sections', $config['section'], ['is_active' => false]],
            ['class-subjects', $link, ['is_active' => false]],
            ['staff', $staff, ['is_active' => false]],
            ['staff', $staff, ['is_teaching_eligible' => false]],
        ];
        foreach ($changes as [$resource, $id, $body]) {
            $this->patchJson(self::ROOT."/{$resource}/{$id}", $body)->assertConflict();
            $this->getJson(self::ROOT."/{$resource}/{$id}")->assertOk()->assertJsonPath('data.'.array_key_first($body), true);
        }
        // Nonmaterial edits remain available, and retirement never deletes referenced rows.
        $this->patchJson(self::ROOT."/sections/{$config['section']}", ['capacity' => 25])->assertOk();
        $this->patchJson(self::ROOT."/teacher-assignments/{$assignment}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/sections/{$config['section']}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/class-subjects/{$link}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/year-classes/{$config['offering']}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/classes/{$config['class']}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/subjects/{$subject}", ['is_active' => false])->assertOk();
        $this->patchJson(self::ROOT."/staff/{$staff}", ['is_teaching_eligible' => false])->assertOk();
        $this->assertDatabaseHas('teacher_assignments', ['id' => $assignment, 'is_active' => false, 'staff_id' => $staff]);
    }

    public function test_closed_year_dependency_is_preserved_but_does_not_block_staff_retirement(): void
    {
        $first = $this->configuration();
        $later = $this->configuration(2028, $first['class']);
        $staff = $this->create('staff', ['employee_no' => 'T001', 'name' => 'Synthetic teacher']);
        $assignment = $this->create('teacher-assignments', [
            'year_id' => $first['year'], 'year_class_id' => $first['offering'], 'section_id' => $first['section'],
            'staff_id' => $staff, 'role' => 'homeroom', 'starts_on' => '2027-08-01',
        ]);
        $this->postJson(self::ROOT."/years/{$first['year']}/activate", ['expected_current_year_id' => null])->assertOk();
        $this->postJson(self::ROOT."/years/{$later['year']}/activate", ['expected_current_year_id' => $first['year']])->assertOk();
        $this->postJson(self::ROOT."/years/{$first['year']}/close")->assertOk();
        $this->patchJson(self::ROOT."/staff/{$staff}", ['is_active' => false])->assertOk();
        $this->getJson(self::ROOT."/teacher-assignments/{$assignment}")->assertOk()
            ->assertJsonPath('data.is_active', true)->assertJsonPath('data.staff_id', $staff);
        $this->patchJson(self::ROOT."/teacher-assignments/{$assignment}", ['is_active' => false])->assertConflict();
    }

    public function test_older_inconsistent_configuration_can_be_repaired_but_cannot_add_active_dependencies(): void
    {
        $config = $this->configuration();
        $scope = ['year_id' => $config['year'], 'year_class_id' => $config['offering']];
        $this->postJson(self::ROOT."/years/{$config['year']}/activate", ['expected_current_year_id' => null])->assertOk();

        // Model a pre-audit configuration where a catalog record was retired before its offering.
        DB::table('classes')->where('id', $config['class'])->update(['is_active' => false]);
        $this->postJson(self::ROOT.'/sections', $scope + ['code' => 'B', 'name' => 'Section B'])
            ->assertUnprocessable()->assertJsonValidationErrors('year_class_id');
        $this->postJson(self::ROOT."/years/{$config['year']}/activate", ['expected_current_year_id' => null])->assertConflict();
        $this->patchJson(self::ROOT."/classes/{$config['class']}", ['is_active' => true])->assertOk();
        $this->postJson(self::ROOT."/years/{$config['year']}/activate", ['expected_current_year_id' => null])->assertOk();

        $subject = $this->create('subjects', ['code' => 'MAT', 'name' => 'Mathematics']);
        $link = $this->create('class-subjects', $scope + ['subject_id' => $subject]);
        $staff = $this->create('staff', ['employee_no' => 'T001', 'name' => 'Synthetic teacher']);
        DB::table('subjects')->where('id', $subject)->update(['is_active' => false]);
        $assignment = $scope + [
            'section_id' => $config['section'], 'staff_id' => $staff, 'class_subject_id' => $link,
            'role' => 'subject', 'starts_on' => '2027-08-01',
        ];
        $this->postJson(self::ROOT.'/teacher-assignments', $assignment)
            ->assertUnprocessable()->assertJsonValidationErrors('class_subject_id');
        $this->patchJson(self::ROOT."/subjects/{$subject}", ['is_active' => true])->assertOk();
        $this->postJson(self::ROOT.'/teacher-assignments', $assignment)->assertCreated();
    }

    private function configuration(int $start = 2027, ?int $class = null): array
    {
        $year = $this->create('years', [
            'code' => "Y{$start}", 'name' => "{$start} session", 'starts_on' => "{$start}-08-01",
            'ends_on' => ($start + 1).'-08-01',
        ]);
        $term = $this->create('terms', [
            'year_id' => $year, 'code' => 'FIRST', 'name' => 'First term', 'starts_on' => "{$start}-08-01",
            'ends_on' => ($start + 1).'-02-01',
        ]);
        $class ??= $this->create('classes', ['code' => 'C4', 'name' => 'Class 4']);
        $offering = $this->create('year-classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->create('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Section A']);

        return compact('year', 'term', 'class', 'offering', 'section');
    }

    private function create(string $resource, array $body): int
    {
        return $this->postJson(self::ROOT."/{$resource}", $body)->assertCreated()->json('data.id');
    }
}
