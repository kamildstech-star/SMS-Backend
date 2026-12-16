<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseSixCoreGateTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private const API = '/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->travelTo(CarbonImmutable::parse('2028-07-20T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
    }

    public function test_school_staff_publish_accurate_result_and_promotion_preserves_prior_finance_attendance_and_enrollment(): void
    {
        $owner = $this->actor('office', Role::ADMINISTRATOR);
        $reviewer = $this->actor('review', Role::ADMINISTRATOR);
        $this->signIn($owner);
        $year = $this->id('/academics/years', ['code' => 'Y27', 'name' => 'Fictional 2027–28',
            'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $next = $this->id('/academics/years', ['code' => 'Y28', 'name' => 'Fictional 2028–29',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01']);
        [$offering, $section] = $this->section($year, '4');
        [$nextOffering, $nextSection] = $this->section($next, '5');
        $term = $this->id('/academics/terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Annual term',
            'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->postJson(self::API."/academics/years/{$year}/activate", ['expected_current_year_id' => null])->assertOk();
        $student = $this->id('/students', ['name' => 'Fictional core gate student', 'date_of_birth' => '2017-03-11']);
        $enroll = $this->postJson(self::API."/students/{$student}/enrollments", [
            'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => '2027-08-01',
        ])->assertCreated()->json('data.enrollments.0');
        $invoice = $this->createFinance($student, $year, $offering);
        $this->createAttendance($student, $year, $section);

        $type = $this->id('/exams/types', ['code' => 'ANNUAL', 'name' => 'Annual examination']);
        $created = $this->postJson(self::API.'/exams', [
            'exam_type_id' => $type, 'year_id' => $year, 'term_id' => $term, 'section_id' => $section,
            'name' => 'Core gate exam', 'roster_on' => '2028-06-01', 'pass_basis_points' => 4000,
        ])->assertCreated()->json('data');
        $path = self::API.'/exams/'.$created['id'];
        $exam = $created;
        $subjectIds = [];
        foreach ([80, 92, 85, 78] as $idx => $score) {
            $day = '2028-06-0'.($idx + 2);
            $subject = $this->id('/academics/subjects', ['code' => 'S'.($idx + 1), 'name' => 'Fictional subject '.($idx + 1)]);
            $assigned = $this->id('/academics/class-subjects', [
                'year_id' => $year, 'year_class_id' => $offering, 'subject_id' => $subject,
            ]);
            $exam = $this->postJson($path.'/subjects', [
                'expected_version' => $exam['version'], 'class_subject_id' => $assigned, 'max_hundredths' => 10000,
                'scheduled_on' => $day, 'starts_at' => '09:00', 'ends_at' => '10:00',
            ])->assertSuccessful()->json('data');
            $line = collect($exam['subjects'])->firstWhere('class_subject_id', $assigned);
            $this->assertNotNull($line);
            $subjectIds[$line['id']] = $score;
        }
        foreach ($subjectIds as $subjectId => $score) {
            $exam = $this->putJson($path.'/marks', [
                'expected_version' => $exam['version'], 'exam_subject_id' => $subjectId,
                'records' => [['student_id' => $student, 'status' => 'scored', 'score_hundredths' => $score * 100]],
            ])->assertOk()->json('data');
        }

        $approval = $this->postJson($path.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->signIn($reviewer);
        $approved = $this->postJson($path.'/approve', ['expected_version' => $approval['version']])->assertOk()->json('data');
        $this->postJson($path.'/publish', ['expected_version' => $approved['version']])->assertOk();
        $this->getJson($path.'/results')->assertOk()->assertJsonPath('data.results.0.student_id', $student)
            ->assertJsonPath('data.results.0.earned_hundredths', 33500)->assertJsonPath('data.results.0.max_hundredths', 40000)
            ->assertJsonPath('data.results.0.percentage_basis_points', 8375);
        $pdf = $this->get($path.'/report-cards/'.$student)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
        $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        $this->signIn($this->actor('parent', 'parent'));
        $this->getJson($path.'/report-cards/'.$student)->assertForbidden();
        $this->getJson(self::API."/students/{$student}/results")->assertForbidden();
        $this->signIn($reviewer);
        $sameYearSection = $this->id('/academics/sections', [
            'year_id' => $year, 'year_class_id' => $offering, 'code' => 'B', 'name' => 'Fictional Section B',
        ]);
        $this->postJson(self::API."/students/{$student}/transfers", [
            'enrollment_id' => $enroll['id'], 'from_placement_id' => $enroll['placements'][0]['id'],
            'year_class_id' => $offering, 'section_id' => $sameYearSection,
            'starts_on' => '2028-05-31', 'reason' => 'Fictional invalid backdated transfer',
        ])->assertConflict();
        $this->patchJson(self::API."/academics/terms/{$term}", ['ends_on' => '2028-06-02'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');

        $prior = $this->historicalFacts($student, $invoice, $enroll['id']);
        $input = [
            'exam_id' => $created['id'], 'reason' => 'Fictional year-end decision after staff review',
            'decisions' => [['student_id' => $student, 'outcome' => 'promote', 'target_section_id' => $nextSection]],
        ];
        $token = $this->postJson(self::API.'/promotions/preview', $input)->assertOk()
            ->assertJsonPath('data.can_execute', true)->json('data.preview_token');
        $this->assertDatabaseMissing('enrollments', ['student_id' => $student, 'year_id' => $next]);
        $request = $input + ['preview_token' => $token, 'idempotency_key' => (string) Str::uuid()];
        $batch = $this->postJson(self::API.'/promotions', $request)->assertSuccessful()->json('data.id');
        $this->assertNotNull($batch);
        $this->postJson(self::API.'/promotions', $request)->assertOk()->assertJsonPath('data.id', $batch);
        $nextId = DB::table('enrollments')->where(['student_id' => $student, 'year_id' => $next])->sole()->id;
        $this->assertDatabaseHas('enrollment_placements', ['enrollment_id' => $nextId, 'year_class_id' => $nextOffering,
            'section_id' => $nextSection, 'starts_on' => '2028-08-01']);
        $this->assertDatabaseHas('active_academic_years', ['school_id' => $this->school->id, 'year_id' => $year]);
        $this->assertSame($prior, $this->historicalFacts($student, $invoice, $enroll['id']));
    }

    private function section(int $year, string $code): array
    {
        $class = $this->id('/academics/classes', ['code' => 'GRADE-'.$code, 'name' => 'Fictional Grade '.$code]);
        $offering = $this->id('/academics/year-classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->id('/academics/sections', ['year_id' => $year, 'year_class_id' => $offering,
            'code' => 'A', 'name' => 'Fictional Section A']);

        return [$offering, $section];
    }

    private function createFinance(int $student, int $year, int $offering): int
    {
        $head = $this->id('/fee-heads', ['code' => 'TUIT', 'name' => 'Fictional fees']);
        $this->id('/fee-structures', ['year_id' => $year, 'year_class_id' => $offering,
            'name' => 'Fictional flat fee', 'starts_on' => '2027-08-01', 'late_fee_paisa' => 0,
            'items' => [['fee_head_id' => $head, 'amount_paisa' => 420000]]]);
        $period = ['year_id' => $year, 'month' => '2027-09', 'cutoff_on' => '2027-09-01', 'due_on' => '2027-09-10'];
        $token = $this->postJson(self::API.'/fee-invoices/generate', $period + ['mode' => 'preview'])
            ->assertOk()->assertJsonPath('data.total_paisa', 420000)->json('data.preview_token');
        $invoice = $this->postJson(self::API.'/fee-invoices/generate', $period + ['mode' => 'issue', 'preview_token' => $token])
            ->assertCreated()->json('data.invoice_ids.0');
        $this->id('/fees/shifts', ['opening_paisa' => 0]);
        $this->postJson(self::API.'/fee-payments', ['method' => 'cash', 'student_id' => $student, 'amount_paisa' => 100000,
            'client_key' => (string) Str::uuid(), 'allocations' => [['invoice_id' => $invoice, 'amount_paisa' => 100000]]])
            ->assertCreated();
        $this->getJson(self::API."/fee-invoices/{$invoice}")->assertOk()->assertJsonPath('data.balance_paisa', 320000);

        return $invoice;
    }

    private function createAttendance(int $student, int $year, int $section): void
    {
        for ($day = 1; $day <= 20; $day++) {
            $date = '2027-09-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT);
            $opened = $this->postJson(self::API.'/attendance/sessions', ['year_id' => $year, 'section_id' => $section, 'date' => $date])
                ->assertCreated()->json('data');
            $path = self::API.'/attendance/sessions/'.$opened['session']['id'];
            $saved = $this->patchJson($path, ['expected_version' => $opened['session']['version'],
                'records' => [['id' => $opened['roster'][0]['id'], 'status' => $day === 20 ? 'absent' : 'present']]])
                ->assertOk()->json('data');
            $this->postJson($path.'/submit', ['expected_version' => $saved['session']['version']])->assertOk();
        }
        $this->getJson(self::API."/students/{$student}/attendance?month=2027-09")->assertOk()
            ->assertJsonPath('data.totals.present', 19)->assertJsonPath('data.totals.eligible', 20)->assertJsonPath('data.totals.attendance_rate', 95);
    }

    private function historicalFacts(int $student, int $invoice, int $annual): array
    {
        return [
            DB::table('fee_invoices')->where('id', $invoice)->get()->toJson(),
            DB::table('fee_payment_allocations')->where('invoice_id', $invoice)->orderBy('id')->get()->toJson(),
            DB::table('student_attendance_records')->where('student_id', $student)->orderBy('id')->get()->toJson(),
            DB::table('enrollments')->where('id', $annual)->get()->toJson(),
            DB::table('enrollment_placements')->where('enrollment_id', $annual)->orderBy('id')->get()->toJson(),
            DB::table('exam_results')->where('student_id', $student)->orderBy('id')->get()->toJson(),
        ];
    }

    private function id(string $route, array $input): int
    {
        return $this->postJson(self::API.$route, $input)->assertCreated()->json('data.id');
    }

    private function actor(string $name, string $role): User
    {
        $user = $this->school->users()->create(['name' => 'Fictional '.$name,
            'email' => $name.'@phase6-gate.example.test', 'password' => Str::random(40), 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $role)->firstOrFail());

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
