<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Students\StudentData;
use App\Domain\Students\StudentRecords;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseSixPromotionsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $admin;

    private array $source;

    private array $target;

    private int $exam;

    private const ROOT = '/api/v1/promotions';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2028-04-01T09:00:00+05:00'));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->account(Role::ADMINISTRATOR);
        $this->signIn($this->admin);
        $this->source = $this->section('A', '2027-04-01', '2028-04-01', 5);
        $this->target = $this->section('B', '2028-04-01', '2029-04-01', 1);
        $term = $this->insert('academic_terms', ['year_id' => $this->source['year_id'], 'code' => 'T1', 'name' => 'Term 1',
            'starts_on' => '2027-04-01', 'ends_on' => '2028-04-01']);
        $type = $this->insert('exam_types', ['code' => 'FINAL', 'name' => 'Final']);
        $this->exam = $this->insert('exams', $this->source + [
            'exam_type_id' => $type, 'term_id' => $term, 'roster_on' => '2028-03-01', 'name' => 'Synthetic final',
            'type_name' => 'Final', 'term_name' => 'Term 1', 'year_name' => 'Source year', 'class_name' => 'Grade A',
            'section_name' => 'Section A', 'school_name' => 'Synthetic school', 'pass_basis_points' => 4000,
            'status' => 'published', 'published_revision' => 1, 'version' => 4,
        ]);
    }

    public function test_preview_is_read_only_capacity_is_checked_and_exact_retry_returns_original_batch(): void
    {
        $a = $this->pupil('A');
        $b = $this->pupil('B');
        $over = $this->request([$this->promote($a), $this->promote($b)]);
        $this->postJson(self::ROOT.'/preview', $over)->assertOk()->assertJsonPath('data.can_execute', false)
            ->assertJsonPath('data.preview_token', null)->assertJsonPath('data.rows.0.disposition', 'conflict');
        $this->assertDatabaseCount('promotion_batches', 0);
        $this->assertDatabaseCount('enrollments', 2);
        $input = $this->request([$this->promote($a)]);
        $other = $this->request([$this->promote($b)]);
        $otherToken = $this->postJson(self::ROOT.'/preview', $other)->assertOk()->json('data.preview_token');
        $token = $this->postJson(self::ROOT.'/preview', $input)->assertOk()->assertJsonPath('data.rows.0.disposition', 'new')->json('data.preview_token');
        $post = $input + ['preview_token' => $token, 'idempotency_key' => (string) Str::uuid()];
        $saved = $this->postJson(self::ROOT, $post)->assertCreated()->assertJsonPath('data.rows.0.outcome', 'promote')->json('data');
        $enrollment = $saved['rows'][0]['target_enrollment_id'];
        $this->assertNotNull($enrollment);
        $this->assertDatabaseHas('enrollments', ['id' => $enrollment, 'student_id' => $a, 'year_id' => $this->target['year_id']]);
        $this->assertDatabaseHas('enrollments', ['student_id' => $a, 'year_id' => $this->source['year_id'], 'ends_on' => null]);
        $this->postJson(self::ROOT, $other + ['preview_token' => $otherToken, 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        DB::table('exams')->where('id', $this->exam)->update(['status' => 'submitted']);
        $this->postJson(self::ROOT, $post)->assertOk()->assertJsonPath('data.id', $saved['id']);
        $this->postJson(self::ROOT, array_replace($post, ['reason' => 'Different recorded reason']))->assertConflict();
        $this->assertDatabaseCount('promotion_batches', 1);
        $this->assertDatabaseCount('promotion_outcomes', 1);
    }

    public function test_exact_future_plan_is_adopted_while_graduation_with_existing_enrollment_is_blocked(): void
    {
        $a = $this->pupil('A');
        $b = $this->pupil('B');
        $existing = app(StudentRecords::class)->enrollWithinLock($this->school, $this->admin, $a, $this->target + ['starts_on' => '2028-04-01']);
        $this->postJson(self::ROOT.'/preview', $this->request([['student_id' => $a, 'outcome' => 'graduate']]))
            ->assertOk()->assertJsonPath('data.rows.0.disposition', 'conflict');
        $payload = $this->request([$this->promote($a), ['student_id' => $b, 'outcome' => 'graduate']]);
        $token = $this->postJson(self::ROOT.'/preview', $payload)->assertOk()->assertJsonPath('data.can_execute', true)
            ->assertJsonPath('data.rows.0.disposition', 'existing')->assertJsonPath('data.rows.1.disposition', 'graduate')->json('data.preview_token');
        $this->postJson(self::ROOT, $payload + ['preview_token' => $token, 'idempotency_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.rows.0.target_enrollment_id', $existing)
            ->assertJsonPath('data.rows.1.target_enrollment_id', null);
        $this->assertDatabaseHas('students', ['id' => $b, 'status' => 'graduated']);
        $this->assertDatabaseCount('enrollments', 3);
        $this->assertDatabaseCount('exam_results', 2);
    }

    public function test_private_endpoints_refuse_unauthorized_access_and_non_roster_students(): void
    {
        $a = $this->pupil('A');
        $this->getJson(self::ROOT.'/candidates?exam_id='.$this->exam)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.0.student_id', $a);
        $this->postJson(self::ROOT.'/preview', $this->request([$this->promote(99999)]))->assertUnprocessable();
        $this->postJson(self::ROOT.'/preview', $this->request([$this->promote($a), $this->promote($a)]))->assertUnprocessable();
        $this->signIn($this->account('parent'));
        $this->getJson(self::ROOT.'/options')->assertForbidden();
        $this->getJson(self::ROOT.'/candidates?exam_id='.$this->exam)->assertForbidden();
        $this->postJson(self::ROOT.'/preview', $this->request([$this->promote($a)]))->assertForbidden();
    }

    public function test_repeat_requires_same_class_and_new_published_revision_invalidates_preview(): void
    {
        $a = $this->pupil('A');
        $sameClass = DB::table('year_classes')->where('id', $this->source['year_class_id'])->value('class_id');
        $offering = $this->insert('year_classes', ['year_id' => $this->target['year_id'], 'class_id' => $sameClass]);
        $section = $this->insert('sections', ['year_id' => $this->target['year_id'], 'year_class_id' => $offering,
            'code' => 'REPEAT', 'name' => 'Repeat section']);
        $this->postJson(self::ROOT.'/preview', $this->request([
            ['student_id' => $a, 'outcome' => 'repeat', 'target_section_id' => $this->target['section_id']],
        ]))->assertOk()->assertJsonPath('data.rows.0.disposition', 'conflict');
        $payload = $this->request([['student_id' => $a, 'outcome' => 'repeat', 'target_section_id' => $section]]);
        $token = $this->postJson(self::ROOT.'/preview', $payload)->assertOk()->assertJsonPath('data.can_execute', true)->json('data.preview_token');

        $revision = (array) DB::table('exam_results')->where('student_id', $a)->first();
        unset($revision['id']);
        $this->insert('exam_results', array_replace($revision, ['revision' => 2]));
        DB::table('exams')->where('id', $this->exam)->update(['published_revision' => 2, 'version' => 5]);
        $key = (string) Str::uuid();
        $this->postJson(self::ROOT, $payload + ['preview_token' => $token, 'idempotency_key' => $key])->assertConflict();
        $this->assertDatabaseCount('promotion_batches', 0);
        $this->assertDatabaseCount('enrollments', 1);
        $fresh = $this->postJson(self::ROOT.'/preview', $payload)->assertOk()->json('data.preview_token');
        $this->postJson(self::ROOT, $payload + ['preview_token' => $fresh, 'idempotency_key' => $key])->assertCreated()
            ->assertJsonPath('data.result_revision', 2)->assertJsonPath('data.rows.0.outcome', 'repeat');
        $this->assertDatabaseCount('enrollments', 2);
    }

    public function test_same_class_section_transfers_preserve_historical_results_and_allow_year_end_decisions(): void
    {
        $promoted = $this->pupil('A');
        $graduated = $this->pupil('B');
        $differentSection = $this->insert('sections', [
            'year_id' => $this->source['year_id'], 'year_class_id' => $this->source['year_class_id'],
            'code' => 'MOVED', 'name' => 'Different section in the same grade',
        ]);
        $placements = [];
        foreach ([$promoted, $graduated] as $student) {
            $result = DB::table('exam_results')->where('student_id', $student)->sole();
            $this->postJson("/api/v1/students/{$student}/transfers", [
                'enrollment_id' => $result->enrollment_id, 'from_placement_id' => $result->placement_id,
                'year_class_id' => $this->source['year_class_id'], 'section_id' => $differentSection,
                'starts_on' => '2028-03-15', 'reason' => 'Ordinary same-grade section move after the final exam',
            ])->assertOk();
            $placements[$student] = DB::table('enrollment_placements')->where('student_id', $student)
                ->where('section_id', $differentSection)->sole()->id;
        }
        $prior = DB::table('exam_results')->orderBy('id')->get()->toJson();
        $payload = $this->request([$this->promote($promoted), ['student_id' => $graduated, 'outcome' => 'graduate']]);
        $token = $this->postJson(self::ROOT.'/preview', $payload)->assertOk()->assertJsonPath('data.can_execute', true)
            ->assertJsonPath('data.rows.0.disposition', 'new')->assertJsonPath('data.rows.1.disposition', 'graduate')->json('data.preview_token');
        $request = $payload + ['preview_token' => $token, 'idempotency_key' => (string) Str::uuid()];
        $batch = $this->postJson(self::ROOT, $request)->assertCreated()->json('data.id');
        $this->postJson(self::ROOT, $request)->assertOk()->assertJsonPath('data.id', $batch);
        $this->assertDatabaseHas('enrollments', ['student_id' => $promoted, 'year_id' => $this->target['year_id']]);
        $this->assertDatabaseHas('enrollment_placements', ['id' => $placements[$graduated], 'ends_on' => '2028-04-01']);
        $this->assertDatabaseHas('enrollment_placements', ['id' => $placements[$promoted], 'ends_on' => null]);
        $this->assertDatabaseHas('students', ['id' => $graduated, 'status' => 'graduated']);
        $this->assertSame($prior, DB::table('exam_results')->orderBy('id')->get()->toJson());
        foreach ([$promoted, $graduated] as $student) {
            $this->assertDatabaseHas('enrollment_placements', ['student_id' => $student,
                'section_id' => $this->source['section_id'], 'ends_on' => '2028-03-15']);
        }
    }

    public function test_promotion_cannot_skip_the_next_configured_academic_year(): void
    {
        $student = $this->pupil('A');
        $later = $this->section('C', '2029-04-01', '2030-04-01', 5);
        $this->getJson(self::ROOT.'/options')->assertOk()->assertJsonPath('data.exams.0.id', $this->exam)
            ->assertJsonPath('data.exams.0.next_year_id', $this->target['year_id']);
        $notNext = ['student_id' => $student, 'outcome' => 'promote', 'target_section_id' => $later['section_id']];
        $this->postJson(self::ROOT.'/preview', $this->request([$notNext]))->assertOk()
            ->assertJsonPath('data.can_execute', false)->assertJsonPath('data.rows.0.disposition', 'conflict');
        $this->assertDatabaseCount('enrollments', 1);
        $this->postJson(self::ROOT.'/preview', $this->request([$this->promote($student)]))->assertOk()
            ->assertJsonPath('data.can_execute', true)->assertJsonPath('data.rows.0.target_year_id', $this->target['year_id']);
    }

    private function promote(int $student): array
    {
        return ['student_id' => $student, 'outcome' => 'promote', 'target_section_id' => $this->target['section_id']];
    }

    private function request(array $decisions): array
    {
        return ['exam_id' => $this->exam, 'decisions' => $decisions, 'reason' => 'Synthetic rollover'];
    }

    private function pupil(string $label): int
    {
        $id = $this->insert('students', ['name' => 'Pupil '.$label, 'admission_no' => 'TEST-'.$label, 'date_of_birth' => '2015-01-01',
            'identity_fingerprint' => hash('sha256', $label), 'status' => 'active']);
        $e = app(StudentRecords::class)->enrollWithinLock($this->school, $this->admin, $id, $this->source + ['starts_on' => '2027-04-01']);
        $placement = DB::table('enrollment_placements')->where('enrollment_id', $e)->value('id');
        $anchor = ['exam_id' => $this->exam, 'student_id' => $id, 'enrollment_id' => $e, 'placement_id' => $placement];
        $this->insert('exam_roster', $anchor + $this->source + ['name' => 'Pupil '.$label, 'admission_no' => 'TEST-'.$label]);
        $this->insert('exam_results', $anchor + ['revision' => 1, 'earned_hundredths' => 33500, 'max_hundredths' => 40000,
            'percentage_basis_points' => 8375, 'outcome' => 'pass', 'grade' => 'A', 'snapshot' => '{}']);

        return $id;
    }

    private function section(string $label, string $start, string $end, int $capacity): array
    {
        $year = $this->insert('academic_years', ['code' => $label, 'name' => 'Year '.$label, 'starts_on' => $start, 'ends_on' => $end, 'status' => 'open']);
        $class = $this->insert('classes', ['code' => $label, 'name' => 'Grade '.$label]);
        $offering = $this->insert('year_classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->insert('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => $label, 'name' => 'Section '.$label, 'capacity' => $capacity]);

        return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section];
    }

    private function insert(string $table, array $row): int
    {
        return StudentData::insert($table, $this->school->id, $row);
    }

    private function account(string $slug): User
    {
        $user = $this->school->users()->create(['name' => 'Synthetic '.$slug, 'email' => $slug.'@promotion.example.test',
            'password' => Str::random(40), 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $slug)->value('id'));

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
