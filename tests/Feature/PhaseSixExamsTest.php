<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Portal\PortalAcademicAlertSource;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseSixExamsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/exams';

    private School $school;

    private User $admin;

    private User $reviewer;

    private User $teacher;

    private int $student;

    private array $scope;

    private array $subjects = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now('UTC')->setDate(2028, 11, 30)->setTime(11, 0));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->makeUser('owner', Role::ADMINISTRATOR);
        $this->reviewer = $this->makeUser('reviewer', Role::ADMINISTRATOR);
        $this->teacher = $this->makeUser('teacher', 'teacher');
        $this->school->roles()->where('slug', 'teacher')->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('name', ['exams.view', 'exams.mark'])->pluck('id'));
        $year = $this->insert('academic_years', ['code' => 'EX28', 'name' => '2028–29', 'status' => 'open', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01']);
        $term = $this->insert('academic_terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Term One', 'starts_on' => '2028-08-01', 'ends_on' => '2028-12-20']);
        $class = $this->insert('classes', ['code' => 'C4', 'name' => 'Grade Four']);
        $scale = $this->insert('grading_scales', ['code' => 'FIX', 'name' => 'Synthetic', 'version' => 1]);
        $this->insert('grading_bands', ['grading_scale_id' => $scale, 'name' => 'B', 'min_score' => '0.00', 'max_score' => '80.00', 'position' => 1]);
        $this->insert('grading_bands', ['grading_scale_id' => $scale, 'name' => 'A', 'min_score' => '80.00', 'max_score' => '100.00', 'position' => 2]);
        $offering = $this->insert('year_classes', ['year_id' => $year, 'class_id' => $class, 'grading_scale_id' => $scale]);
        $section = $this->insert('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Section A']);
        $this->scope = ['year_id' => $year, 'term_id' => $term, 'section_id' => $section];
        $this->student = $this->insert('students', ['admission_no' => 'FIX-001', 'name' => 'Fictional Pupil', 'date_of_birth' => '2016-02-09',
            'identity_fingerprint' => hash('sha256', 'fictional fixture'), 'status' => 'active']);
        $enrollment = $this->insert('enrollments', ['year_id' => $year, 'student_id' => $this->student, 'starts_on' => '2028-08-01']);
        $this->insert('enrollment_placements', ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section,
            'student_id' => $this->student, 'enrollment_id' => $enrollment, 'starts_on' => '2028-08-01', 'cause' => 'admission', 'created_by' => $this->admin->id]);
        foreach (['English', 'Math', 'Science', 'History'] as $i => $name) {
            $subject = $this->insert('subjects', ['code' => 'S'.$i, 'name' => $name]);
            $this->subjects[] = $this->insert('class_subjects', ['year_id' => $year, 'year_class_id' => $offering, 'subject_id' => $subject]);
        }
        $staff = $this->insert('staff', ['name' => 'Fictional teacher', 'employee_no' => 'F1', 'user_id' => $this->teacher->id]);
        $this->insert('teacher_assignments', ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section,
            'staff_id' => $staff, 'class_subject_id' => $this->subjects[0], 'role' => 'subject', 'starts_on' => '2028-08-01']);
    }

    public function test_workflow_exact_results_private_report_and_immutable_publication_history(): void
    {
        $this->sign($this->admin);
        $type = $this->postJson(self::API.'/types', ['code' => 'FINAL', 'name' => 'Final'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/options')->assertOk()->assertJsonCount(4, 'data.class_subjects');
        $exam = $this->postJson(self::API, $this->scope + ['exam_type_id' => $type, 'name' => 'Fictional exam', 'roster_on' => '2028-11-01',
            'pass_basis_points' => 4000])->assertCreated()->assertJsonCount(1, 'data.roster')->json('data');
        $url = self::API.'/'.$exam['id'];
        foreach ($this->subjects as $i => $course) {
            $exam = $this->postJson($url.'/subjects', ['expected_version' => $exam['version'], 'class_subject_id' => $course,
                'max_hundredths' => 10000, 'scheduled_on' => '2028-11-0'.($i + 1), 'starts_at' => '08:30', 'ends_at' => '09:30'])
                ->assertCreated()->json('data');
        }
        $subjects = $exam['subjects'];
        $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertUnprocessable();
        $this->getJson($url.'/results')->assertNotFound();
        $this->sign($this->teacher);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.subjects')->assertJsonPath('data.subjects.0.id', $subjects[0]['id']);
        $this->sendMark($url, $exam, $subjects[1]['id'], 9200)->assertForbidden();
        $this->sendMark($url, $exam, $subjects[0]['id'], 10001)->assertUnprocessable();
        $exam = $this->sendMark($url, $exam, $subjects[0]['id'], 8000)->assertOk()->assertJsonCount(1, 'data.marks')->json('data');
        $this->sign($this->admin);
        foreach ([9200, 8500, 7800] as $i => $mark) {
            $exam = $this->sendMark($url, $exam, $subjects[$i + 1]['id'], $mark)->assertOk()->json('data');
        }
        $exam = $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertForbidden();
        $this->sign($this->reviewer);
        $exam = $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $alertCutoff = now()->subSeconds(1)->toDateTimeString();
        $this->assertSame([], iterator_to_array(PortalAcademicAlertSource::candidates($alertCutoff)));
        $exam = $this->postJson($url.'/publish', ['expected_version' => $exam['version']])->assertOk()->assertJsonPath('data.published_revision', 1)->json('data');
        $firstResultAlert = iterator_to_array(PortalAcademicAlertSource::candidates($alertCutoff));
        $this->assertCount(1, $firstResultAlert);
        $firstResultAlert = $firstResultAlert[0];
        $this->assertSame(PortalAcademicAlertSource::RESULT, $firstResultAlert['type']);
        $this->assertSame($this->student, $firstResultAlert['student_id']);
        $this->assertTrue(PortalAcademicAlertSource::visible((object) $firstResultAlert));
        $this->getJson($url.'/results')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.results.0.earned_hundredths', 33500)->assertJsonPath('data.results.0.max_hundredths', 40000)
            ->assertJsonPath('data.results.0.percentage_basis_points', 8375)->assertJsonPath('data.results.0.grade', 'A');
        $pdf = $this->get($url.'/report-cards/'.$this->student)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $parent = $this->makeUser('parent', 'parent');
        $this->sign($parent);
        $this->getJson('/api/v1/students/'.$this->student.'/results')->assertForbidden();
        $this->getJson($url.'/report-cards/'.$this->student)->assertForbidden();
        $this->sign($this->admin);
        $exam = $this->postJson($url.'/revise', ['expected_version' => $exam['version'], 'reason' => 'Fictional review correction'])->assertOk()->json('data');
        $exam = $this->sendMark($url, $exam, $subjects[0]['id'], 6800)->assertOk()->json('data');
        $this->getJson($url.'/results')->assertOk()->assertJsonPath('data.results.0.percentage_basis_points', 8375);
        $this->assertSame([$firstResultAlert], iterator_to_array(PortalAcademicAlertSource::candidates($alertCutoff)));
        $exam = $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($this->reviewer);
        $exam = $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->postJson($url.'/publish', ['expected_version' => $exam['version']])->assertOk()->assertJsonPath('data.published_revision', 2);
        $updatedAlert = iterator_to_array(PortalAcademicAlertSource::candidates($alertCutoff));
        $this->assertCount(1, $updatedAlert);
        $this->assertNotSame($firstResultAlert['subject_id'], $updatedAlert[0]['subject_id']);
        $this->assertFalse(PortalAcademicAlertSource::visible((object) $firstResultAlert));
        $this->assertTrue(PortalAcademicAlertSource::visible((object) $updatedAlert[0]));
        $this->getJson($url.'/results')->assertOk()->assertJsonPath('data.results.0.percentage_basis_points', 8075);
        $this->getJson($url.'/results?revision=1')->assertOk()->assertJsonPath('data.results.0.percentage_basis_points', 8375);
        $this->assertDatabaseCount('exam_results', 2);
    }

    public function test_roster_refresh_preserves_unaffected_draft_marks_and_blocks_incomplete_publication(): void
    {
        $this->sign($this->admin);
        $type = $this->postJson(self::API.'/types', ['code' => 'MID', 'name' => 'Midterm'])->assertCreated()->json('data.id');
        $exam = $this->postJson(self::API, $this->scope + ['exam_type_id' => $type, 'name' => 'Dated roster exam', 'roster_on' => '2028-11-01',
            'pass_basis_points' => 4000])->assertCreated()->json('data');
        $url = self::API.'/'.$exam['id'];
        $exam = $this->postJson($url.'/subjects', ['expected_version' => $exam['version'], 'class_subject_id' => $this->subjects[0],
            'max_hundredths' => 20000, 'scheduled_on' => '2028-11-02', 'starts_at' => '08:30', 'ends_at' => '09:30'])->assertCreated()->json('data');
        $subject = $exam['subjects'][0]['id'];
        // Exact 39.995%, displayed as 40.00%, must not pass a strict 40% cutoff.
        $exam = $this->sendMark($url, $exam, $subject, 7999)->assertOk()->json('data');
        $new = $this->insert('students', ['admission_no' => 'FIX-002', 'name' => 'Backdated Fictional Pupil', 'date_of_birth' => '2016-04-09',
            'identity_fingerprint' => hash('sha256', 'new fictional fixture'), 'status' => 'active']);
        $enrollment = $this->insert('enrollments', ['year_id' => $this->scope['year_id'], 'student_id' => $new, 'starts_on' => '2028-10-23']);
        $this->insert('enrollment_placements', ['year_id' => $this->scope['year_id'], 'year_class_id' => $exam['year_class_id'], 'section_id' => $this->scope['section_id'],
            'student_id' => $new, 'enrollment_id' => $enrollment, 'starts_on' => '2028-10-23', 'cause' => 'admission', 'created_by' => $this->admin->id]);
        $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertConflict();
        $exam = $this->postJson($url.'/refresh-roster', ['expected_version' => $exam['version'], 'reason' => 'Include the verified enrollment'])
            ->assertOk()->assertJsonCount(2, 'data.roster')->assertJsonCount(1, 'data.marks')->assertJsonPath('data.marks.0.score_hundredths', 7999)->json('data');
        $exam = $this->putJson($url.'/marks', ['expected_version' => $exam['version'], 'exam_subject_id' => $subject,
            'records' => [['student_id' => $new, 'status' => 'exempt']]])->assertOk()->json('data');
        $exam = $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($this->reviewer);
        $exam = $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->postJson($url.'/publish', ['expected_version' => $exam['version']])->assertOk();
        $this->getJson($url.'/results')->assertOk()->assertJsonPath('data.results.0.percentage_basis_points', 4000)
            ->assertJsonPath('data.results.0.outcome', 'fail')->assertJsonPath('data.results.1.outcome', 'not_assessed')
            ->assertJsonPath('data.results.1.percentage_basis_points', null)->assertJsonPath('data.performance.0.exempt', 1);
    }

    public function test_year_rollover_cannot_strand_assessments_and_delegated_principal_can_review(): void
    {
        $this->sign($this->admin);
        $type = $this->postJson(self::API.'/types', ['code' => 'CLOSE', 'name' => 'Closing fixture'])->assertCreated()->json('data.id');
        $exam = $this->postJson(self::API, $this->scope + ['exam_type_id' => $type, 'name' => 'Closing exam',
            'roster_on' => '2028-11-01', 'pass_basis_points' => 4000])->assertCreated()->json('data');
        $url = self::API.'/'.$exam['id'];
        $year = $this->scope['year_id'];
        $section = $this->scope['section_id'];
        $this->postJson("/api/v1/academics/years/{$year}/activate", ['expected_current_year_id' => null])->assertOk();
        $nextYear = $this->insert('academic_years', ['code' => 'EX29', 'name' => '2029–30', 'status' => 'planned',
            'starts_on' => '2029-08-01', 'ends_on' => '2030-08-01']);
        $this->insert('academic_terms', ['year_id' => $nextYear, 'code' => 'T1', 'name' => 'Term One',
            'starts_on' => '2029-08-01', 'ends_on' => '2030-08-01']);
        $class = DB::table('year_classes')->where('id', $exam['year_class_id'])->value('class_id');
        $offering = $this->insert('year_classes', ['year_id' => $nextYear, 'class_id' => $class]);
        $this->insert('sections', ['year_id' => $nextYear, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'New section']);
        $this->postJson("/api/v1/academics/years/{$nextYear}/activate", ['expected_current_year_id' => $year])->assertOk();
        $close = "/api/v1/academics/years/{$year}/close";
        $this->postJson(self::API, $this->scope + ['exam_type_id' => $type, 'name' => 'Unused empty draft',
            'roster_on' => '2028-11-01', 'pass_basis_points' => 4000])->assertCreated();
        foreach ([0, 1, 2] as $index) {
            $data = ['expected_version' => $exam['version'], 'class_subject_id' => $this->subjects[$index],
                'max_hundredths' => 10000, 'scheduled_on' => '2028-11-0'.($index + 2), 'starts_at' => '08:30', 'ends_at' => '09:30'];
            if ($index === 1) {
                $this->postJson($url.'/subjects', array_replace($data, ['scheduled_on' => '2028-11-02']))
                    ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
            }
            $exam = $this->postJson($url.'/subjects', $data)->assertCreated()->json('data');
        }
        $subjects = $exam['subjects'];
        $exam = $this->sendMark($url, $exam, $subjects[0]['id'], 7500)->assertOk()->json('data');
        $this->postJson($close)->assertConflict();
        $this->assertDatabaseHas('academic_years', ['id' => $year, 'status' => 'open']);
        foreach (['absent', 'exempt'] as $index => $status) {
            $exam = $this->putJson($url.'/marks', ['expected_version' => $exam['version'], 'exam_subject_id' => $subjects[$index + 1]['id'],
                'records' => [['student_id' => $this->student, 'status' => $status]]])->assertOk()->json('data');
        }
        $exam = $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->postJson($close)->assertConflict();
        foreach (['parent', 'student'] as $role) {
            $this->sign($this->makeUser('unpublished-'.$role, $role));
            $this->getJson($url.'/results')->assertForbidden();
            $this->getJson($url.'/report-cards/'.$this->student)->assertForbidden();
        }
        $principal = $this->makeUser('actual-principal', 'principal');
        $this->school->roles()->where('slug', 'principal')->firstOrFail()->permissions()->syncWithoutDetaching(
            Permission::query()->whereIn('name', ['exams.view', 'exams.all', 'exams.approve', 'exams.publish'])->pluck('id'));
        $this->sign($principal);
        $exam = $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->assertDatabaseHas('exams', ['id' => $exam['id'], 'section_id' => $section, 'approved_by' => $principal->id]);
        $this->sign($this->admin);
        $this->postJson($close)->assertConflict();
        $this->sign($principal);
        $exam = $this->postJson($url.'/publish', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($this->admin);
        $exam = $this->postJson($url.'/revise', ['expected_version' => $exam['version'], 'reason' => 'Review prior publication'])->assertOk()->json('data');
        $this->postJson($close)->assertConflict();
        $exam = $this->postJson($url.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($principal);
        $exam = $this->postJson($url.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($this->admin);
        $this->postJson($url.'/publish', ['expected_version' => $exam['version']])->assertOk();
        $this->postJson($close)->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson($url.'/results?revision=1')->assertOk()->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.results.0.earned_hundredths', 7500)->assertJsonPath('data.results.0.max_hundredths', 20000)
            ->assertJsonPath('data.results.0.percentage_basis_points', 3750)->assertJsonPath('data.results.0.outcome', 'fail')
            ->assertJsonPath('data.performance.1.absent', 1)->assertJsonPath('data.performance.1.average_basis_points', 0)
            ->assertJsonPath('data.performance.2.exempt', 1)->assertJsonPath('data.performance.2.average_basis_points', null);
        $pdf = $this->get($url.'/report-cards/'.$this->student.'?revision=1')->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="report-card-'.$exam['id'].'-'.$this->student.'-r1.pdf"');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    private function sendMark(string $url, array $exam, int $subject, int $value)
    {
        return $this->putJson($url.'/marks', ['expected_version' => $exam['version'], 'exam_subject_id' => $subject,
            'records' => [['student_id' => $this->student, 'status' => 'scored', 'score_hundredths' => $value]]]);
    }

    private function insert(string $table, array $values): int
    {
        return DB::table($table)->insertGetId($values + ['school_id' => $this->school->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function makeUser(string $label, string $role): User
    {
        $user = $this->school->users()->create(['name' => $label, 'email' => $label.'@phase6.example.test',
            'password' => 'Fictional Results Test Secret!', 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $user;
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
