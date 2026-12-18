<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Portal\PortalAccess;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseEightPortalIdentityTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private const IDENTITIES = self::API.'/portal-identities';

    private const CHILDREN = self::API.'/portal/children';

    private School $school;

    private User $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->travelTo(CarbonImmutable::parse('2028-07-20T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
        foreach ([
            PortalAccess::VIEW => ['View verified family portal', ['parent', 'student']],
            PortalAccess::MANAGE => ['Verify or revoke portal account links', [Role::ADMINISTRATOR]],
        ] as $permission => [$label, $roles]) {
            $id = Permission::query()->firstOrCreate(['name' => $permission], ['label' => $label])->id;
            foreach ($this->school->roles()->whereIn('slug', $roles)->get() as $role) {
                $role->permissions()->syncWithoutDetaching([$id]);
            }
        }
        $this->office = $this->actor('office', Role::ADMINISTRATOR);
    }

    public function test_parent_access_needs_verified_identity_and_each_current_verified_child_relationship(): void
    {
        $parent = $this->actor('parent', 'parent');
        $this->sign($parent);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonPath('viewer_kind', 'parent')->assertJsonCount(0, 'data');
        $this->getJson(self::IDENTITIES.'/options')->assertForbidden();

        $this->sign($this->office);
        $a = $this->student('First');
        $b = $this->student('Second');
        $unrelated = $this->student('Pickup');
        $guardian = $this->id('/guardians', ['name' => 'Fictional authorized guardian']);
        $unverified = $this->relationship($unrelated, $guardian, false);
        $this->postJson(self::IDENTITIES, ['user_id' => $parent->id, 'guardian_id' => $guardian, 'reason' => 'Fictional school identity review'])->assertUnprocessable();
        DB::table('student_guardians')->where('id', $unverified)->update(['can_pick_up' => true]);
        $linkA = $this->relationship($a, $guardian, true);
        $this->relationship($b, $guardian, true);
        $this->getJson(self::IDENTITIES.'/options?q=Fictional')
            ->assertOk()->assertJsonPath('data.accounts.0.kind', 'parent')->assertJsonPath('data.guardians.0.id', $guardian);
        $identity = $this->postJson(self::IDENTITIES, ['user_id' => $parent->id, 'guardian_id' => $guardian, 'reason' => 'Fictional school identity review'])
            ->assertCreated()->assertJsonPath('data.kind', 'parent')->assertJsonMissingPath('data.email_fingerprint')->json('data.id');
        $this->postJson(self::IDENTITIES, ['user_id' => $parent->id, 'guardian_id' => $guardian, 'reason' => 'Fictional repeat'])->assertConflict();
        $this->postJson(self::IDENTITIES, ['user_id' => $this->office->id, 'student_id' => $a, 'reason' => 'Fictional own account'])->assertForbidden();

        $this->sign($parent);
        $this->getJson(self::CHILDREN)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data');
        $this->getJson(self::CHILDREN.'/'.$a)->assertOk()->assertJsonPath('data.student.id', $a)->assertJsonMissingPath('data.student.date_of_birth');
        $this->getJson(self::CHILDREN.'/'.$b)->assertOk()->assertJsonPath('data.student.id', $b);
        $this->getJson(self::CHILDREN.'/'.$unrelated)->assertNotFound();
        $this->deleteJson(self::IDENTITIES.'/'.$identity, ['reason' => 'Fictional self revoke'])->assertForbidden();

        $this->sign($this->office);
        $this->postJson(self::API."/students/{$a}/guardians/{$linkA}/revoke", ['reason' => 'Fictional relationship revoked'])->assertOk();
        $this->sign($parent);
        $this->getJson(self::CHILDREN.'/'.$a)->assertNotFound();
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b);

        $this->sign($this->office);
        $this->deleteJson(self::IDENTITIES.'/'.$identity, ['reason' => 'Fictional access withdrawn'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->sign($parent);
        $this->getJson(self::CHILDREN.'/'.$b)->assertNotFound();
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_student_scope_fails_closed_on_other_account_role_school_or_email_and_preserves_reverification_history(): void
    {
        $student = $this->actor('student', 'student');
        $replacement = $this->actor('replacement', 'student');
        $this->sign($this->office);
        $a = $this->student('Own');
        $b = $this->student('Other');
        $outside = School::query()->create(['code' => 'ELSEWHERE', 'name' => 'Fictional other school']);
        $remote = $outside->users()->create(['name' => 'Fictional outside', 'email' => 'outside@phase8.example.test', 'password' => 'Synthetic fixture outside passphrase!', 'is_active' => true]);

        $this->postJson(self::IDENTITIES, ['user_id' => $remote->id, 'student_id' => $a, 'reason' => 'Fictional account from wrong school'])->assertNotFound();
        $id = $this->bind($student, $a);
        $this->postJson(self::IDENTITIES, ['user_id' => $replacement->id, 'student_id' => $a, 'reason' => 'Fictional duplicate'])->assertConflict();
        $this->sign($student);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonPath('viewer_kind', 'student')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a);
        $this->getJson(self::CHILDREN.'/'.$b)->assertNotFound();

        $teacher = $this->school->roles()->where('slug', 'teacher')->firstOrFail();
        $student->roles()->attach($teacher);
        $this->sign($student);
        $this->getJson(self::CHILDREN)->assertForbidden();
        $student->roles()->detach($teacher);
        $student->update(['email' => 'new-address@phase8.example.test']);
        $this->sign($student);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CHILDREN.'/'.$a)->assertNotFound();

        $this->sign($this->office);
        $this->deleteJson(self::IDENTITIES.'/'.$id, ['reason' => 'Fictional account replaced'])->assertOk();
        $new = $this->bind($replacement, $a);
        $this->assertNotSame($id, $new);
        $this->assertDatabaseCount('portal_identities', 2);
        $this->sign($replacement);
        $this->getJson(self::CHILDREN.'/'.$a)->assertOk();
        $replacement->update(['is_active' => false]);
        $this->sign($replacement);
        $this->getJson(self::CHILDREN)->assertUnauthorized();
    }

    public function test_email_change_revokes_verified_access_until_a_new_school_verification(): void
    {
        $account = $this->actor('address-review', 'student');
        $address = $account->email;
        $this->sign($this->office);
        $student = $this->student('Address review');
        $old = $this->bind($account, $student);
        $this->patchJson(self::API.'/users/'.$account->id, ['email' => 'changed@phase8.example.test'])->assertOk();
        $this->assertDatabaseHas('portal_identities', [
            'id' => $old, 'revoked_reason' => 'Account email changed.', 'revoked_by' => $this->office->id,
        ]);
        $this->patchJson(self::API.'/users/'.$account->id, ['email' => $address])->assertOk();
        $this->sign($account);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CHILDREN.'/'.$student)->assertNotFound();
        $this->sign($this->office);
        $this->assertNotSame($old, $this->bind($account, $student));
        $this->sign($account);
        $this->getJson(self::CHILDREN.'/'.$student)->assertOk();
        $this->assertDatabaseCount('portal_identities', 2);
    }

    public function test_linked_student_reads_only_official_attendance_own_fees_class_schedule_and_published_report(): void
    {
        $reviewer = $this->actor('reviewer', Role::ADMINISTRATOR);
        $account = $this->actor('academic-child', 'student');
        $parent = $this->actor('academic-parent', 'parent');
        $otherParent = $this->actor('unrelated-parent', 'parent');
        $unlinked = $this->actor('unlinked-parent', 'parent');
        $this->sign($this->office);
        $student = $this->student('Academic', false);
        $year = $this->id('/academics/years', ['code' => 'Y27', 'name' => 'Fictional year', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $base = $this->id('/academics/classes', ['name' => 'Fictional grade', 'code' => 'G7']);
        $class = $this->id('/academics/year-classes', ['year_id' => $year, 'class_id' => $base]);
        $section = $this->id('/academics/sections', ['year_id' => $year, 'year_class_id' => $class, 'code' => 'A', 'name' => 'Fictional classroom']);
        $term = $this->id('/academics/terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Fictional term', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->postJson(self::API."/academics/years/{$year}/activate", ['expected_current_year_id' => null])->assertOk();
        $this->postJson(self::API."/students/{$student}/enrollments", ['year_id' => $year, 'year_class_id' => $class, 'section_id' => $section, 'starts_on' => '2027-08-01'])->assertCreated();
        $this->bind($account, $student);
        $sibling = $this->student('Academic sibling');
        $other = $this->student('Unrelated child');
        $guardian = $this->id('/guardians', ['name' => 'Fictional parent']);
        $otherGuardian = $this->id('/guardians', ['name' => 'Fictional unrelated parent']);
        $this->relationship($student, $guardian, true);
        $this->relationship($sibling, $guardian, true);
        $this->relationship($other, $otherGuardian, true);
        foreach ([[$parent, $guardian], [$otherParent, $otherGuardian]] as [$family, $guardianId]) {
            $this->postJson(self::IDENTITIES, ['user_id' => $family->id, 'guardian_id' => $guardianId,
                'reason' => 'Fictional account verified separately'])->assertCreated();
        }

        $head = $this->id('/fee-heads', ['name' => 'Fictional tuition', 'code' => 'FIC']);
        $this->id('/fee-structures', ['year_id' => $year, 'year_class_id' => $class, 'name' => 'Fictional flat fee',
            'starts_on' => '2027-08-01', 'late_fee_paisa' => 0, 'items' => [['fee_head_id' => $head, 'amount_paisa' => 420000]]]);
        $period = ['year_id' => $year, 'month' => '2028-07', 'cutoff_on' => '2028-07-01', 'due_on' => '2028-07-25'];
        $preview = $this->postJson(self::API.'/fee-invoices/generate', $period + ['mode' => 'preview'])->assertOk()->json('data.preview_token');
        $this->postJson(self::API.'/fee-invoices/generate', $period + ['mode' => 'issue', 'preview_token' => $preview])->assertCreated();

        DB::table('portal_alert_rollout')->where('id', 1)->update(['starts_at' => '2028-07-20 07:59:59']);
        $absenceRecord = null;
        $draftAbsence = null;
        foreach (['2028-06-15', '2028-07-17', '2028-07-18'] as $day) {
            $attendance = $this->postJson(self::API.'/attendance/sessions', ['year_id' => $year, 'section_id' => $section, 'date' => $day])->assertCreated()->json('data');
            $record = self::API.'/attendance/sessions/'.$attendance['session']['id'];
            $marked = $this->patchJson($record, ['expected_version' => $attendance['session']['version'],
                'records' => [['id' => $attendance['roster'][0]['id'], 'status' => $day === '2028-07-17' ? 'present' : 'absent']]])->assertOk()->json('data');
            if ($day !== '2028-07-18') {
                $this->postJson($record.'/submit', ['expected_version' => $marked['session']['version']])->assertOk();
                if ($day === '2028-06-15') {
                    $absenceRecord = $attendance['roster'][0]['id'];
                }
            } else {
                $draftAbsence = [$record, $marked['session']['version'], $attendance['roster'][0]['id']];
            }
        }

        $subject = $this->id('/academics/subjects', ['code' => 'S1', 'name' => 'Fictional mathematics']);
        $course = $this->id('/academics/class-subjects', ['year_id' => $year, 'year_class_id' => $class, 'subject_id' => $subject]);
        $staff = DB::table('staff')->insertGetId(['school_id' => $this->school->id, 'name' => 'Fictional teacher', 'employee_no' => 'T8', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('teacher_assignments')->insert(['school_id' => $this->school->id, 'year_id' => $year, 'year_class_id' => $class,
            'section_id' => $section, 'class_subject_id' => $course, 'staff_id' => $staff, 'role' => 'subject',
            'starts_on' => '2027-08-01', 'created_at' => now(), 'updated_at' => now()]);
        $room = $this->id('/timetable/rooms', ['name' => 'Fictional lab', 'code' => 'LAB']);
        $slotPeriod = $this->id('/timetable/periods', ['name' => 'Fictional morning', 'starts_at' => '08:30', 'ends_at' => '09:15']);
        $this->id('/timetable', ['year_id' => $year, 'section_id' => $section, 'class_subject_id' => $course,
            'teacher_id' => $staff, 'room_id' => $room, 'period_id' => $slotPeriod, 'weekday' => 4]);

        $type = $this->id('/exams/types', ['code' => 'FINAL', 'name' => 'Fictional final']);
        $exam = $this->postJson(self::API.'/exams', ['year_id' => $year, 'term_id' => $term, 'section_id' => $section,
            'exam_type_id' => $type, 'name' => 'Fictional academic result', 'roster_on' => '2028-06-01', 'pass_basis_points' => 4000])->assertCreated()->json('data');
        $examUrl = self::API.'/exams/'.$exam['id'];
        $resultUrl = self::CHILDREN.'/'.$student.'/report-cards/'.$exam['id'];
        $this->sign($account);
        $this->getJson(self::CHILDREN.'/'.$student)->assertOk()->assertJsonCount(0, 'data.results')
            ->assertJsonPath('data.attendance.recorded', 1)->assertJsonPath('data.attendance.present', 1)->assertJsonPath('data.attendance.absent', 0)
            ->assertJsonPath('data.fees.outstanding_paisa', 420000)->assertJsonPath('data.timetable.0.room', 'Fictional lab');
        $this->getJson($resultUrl)->assertNotFound();
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $feed = self::API.'/portal/notifications';
        $absenceId = $this->getJson($feed)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Attendance notice')->json('data.0.id');
        $this->sign($parent);
        $this->getJson(self::CHILDREN.'/'.$student)->assertOk()->assertJsonCount(0, 'data.results');
        $this->getJson($resultUrl)->assertNotFound();

        $this->sign($this->office);
        $exam = $this->postJson($examUrl.'/subjects', ['expected_version' => $exam['version'], 'class_subject_id' => $course,
            'max_hundredths' => 10000, 'scheduled_on' => '2028-06-09', 'starts_at' => '09:00', 'ends_at' => '10:00'])->assertSuccessful()->json('data');
        $exam = $this->putJson($examUrl.'/marks', ['expected_version' => $exam['version'], 'exam_subject_id' => $exam['subjects'][0]['id'],
            'records' => [['student_id' => $student, 'status' => 'scored', 'score_hundredths' => 8375]]])->assertOk()->json('data');
        $exam = $this->postJson($examUrl.'/submit', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->sign($reviewer);
        $exam = $this->postJson($examUrl.'/approve', ['expected_version' => $exam['version']])->assertOk()->json('data');
        $this->postJson($examUrl.'/publish', ['expected_version' => $exam['version']])->assertOk();

        $this->sign($account);
        $this->getJson(self::CHILDREN.'/'.$student)->assertOk()->assertJsonPath('data.results.0.percent_basis_points', 8375)->assertJsonPath('data.results.0.revision', 1);
        $pdf = $this->get($resultUrl.'?revision=1')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->getJson($resultUrl.'?revision=2')->assertNotFound();
        $this->getJson($examUrl.'/results')->assertForbidden();

        $this->sign($parent);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::CHILDREN.'/'.$sibling)->assertOk();
        $this->getJson(self::CHILDREN.'/'.$other)->assertNotFound();
        $this->getJson(self::CHILDREN.'/'.$student.'/attendance?month=2028-06')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.absent', 1)
            ->assertJsonPath('data.days.0.date', '2028-06-15')->assertJsonMissingPath('data.days.0.reason');
        $this->getJson(self::CHILDREN.'/'.$student.'/attendance?month=2028-08')->assertUnprocessable();
        $this->getJson(self::CHILDREN.'/'.$student.'/attendance?month=2028-13')->assertUnprocessable();
        $this->get($resultUrl)->assertOk();
        $overview = $this->getJson(self::CHILDREN.'/'.$student)->assertOk()->assertJsonPath('data.fees.outstanding_paisa', 420000)
            ->assertJsonPath('data.fees.invoices.0.issued_paisa', 420000)->assertJsonCount(0, 'data.fees.receipts');
        $invoice = $overview->json('data.fees.invoices.0.id');

        $this->travelTo(CarbonImmutable::parse('2028-07-25T08:00:00Z'));
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $notices = $this->getJson($feed)->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertEqualsCanonicalizing(['Attendance notice', 'Exam result published', 'Fee payment reminder'], array_column($notices, 'title'));
        foreach ($notices as $notice) {
            $this->assertStringContainsString('Fictional Academic:', $notice['body']);
        }
        $this->postJson($feed.'/'.$absenceId.'/read')->assertOk();
        $this->sign($otherParent);
        $this->getJson($feed)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($feed.'/'.$absenceId.'/read')->assertNotFound();

        $this->sign($this->office);
        $version = (int) DB::table('student_attendance_records')->where('id', $absenceRecord)->value('version');
        $correction = $this->id('/attendance/records/'.$absenceRecord.'/amend', [
            'expected_record_version' => $version, 'new_status' => 'present', 'reason' => 'Fictional correction',
        ]);
        [$draftPath, $draftVersion, $draftRecord] = $draftAbsence;
        $this->postJson($draftPath.'/submit', ['expected_version' => $draftVersion])->assertOk();
        $earlyVersion = (int) DB::table('student_attendance_records')->where('id', $draftRecord)->value('version');
        $earlyCorrection = $this->id('/attendance/records/'.$draftRecord.'/amend', [
            'expected_record_version' => $earlyVersion, 'new_status' => 'present', 'reason' => 'Fictional correction before delivery',
        ]);
        $this->sign($reviewer);
        foreach ([$correction, $earlyCorrection] as $approvedCorrection) {
            $this->postJson(self::API.'/attendance/amendments/'.$approvedCorrection.'/approve', ['expected_version' => 1])->assertOk();
        }
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->assertSame(1, DB::table('portal_notification_events')->where('type', 'absence.recorded')->count());
        $this->assertSame(1, DB::table('portal_notification_events')->where('type', 'absence.corrected')->count());
        $this->sign($parent);
        $updated = $this->getJson($feed)->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertEqualsCanonicalizing(['Attendance updated', 'Exam result published', 'Fee payment reminder'], array_column($updated, 'title'));
        $this->postJson($feed.'/'.$absenceId.'/read')->assertNotFound();

        $this->sign($this->office);
        $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 0])->assertCreated();
        foreach ([100000 => 320000, 320000 => 0] as $amount => $balance) {
            $this->sign($this->office);
            $payment = $this->postJson(self::API.'/fee-payments', [
                'method' => 'cash', 'student_id' => $student, 'amount_paisa' => $amount, 'client_key' => (string) Str::uuid(),
                'allocations' => [['invoice_id' => $invoice, 'amount_paisa' => $amount]],
            ])->assertCreated()->json('data');
            $this->getJson(self::API.'/fees/ledger?student_id='.$student)->assertOk()->assertJsonPath('data.balance_paisa', $balance);
            $receipt = $payment['id'];
            $this->sign($parent);
            $this->getJson(self::CHILDREN.'/'.$student)->assertOk()->assertJsonPath('data.fees.outstanding_paisa', $balance)
                ->assertJsonPath('data.fees.receipts.0.receipt_no', $payment['receipt_no'])
                ->assertJsonPath('data.fees.receipts.0.amount_paisa', $amount)->assertJsonMissingPath('data.fees.receipts.0.bank_reference');
            foreach (['invoices/'.$invoice, 'receipts/'.$receipt] as $document) {
                $route = '/'.$document.'/pdf';
                $response = $this->get(self::CHILDREN.'/'.$student.$route)->assertOk()
                    ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Content-Type', 'application/pdf');
                $this->assertStringStartsWith('%PDF-', $response->getContent());
                $this->getJson(self::CHILDREN.'/'.$sibling.$route)->assertNotFound();
                $this->sign($otherParent);
                $this->getJson(self::CHILDREN.'/'.$other.$route)->assertNotFound();
                $this->getJson(self::CHILDREN.'/'.$student.$route)->assertNotFound();
                $this->sign($parent);
            }
        }
        $this->sign($parent);
        $this->getJson($feed)->assertOk()->assertJsonCount(2, 'data');
        $this->sign($otherParent);
        $this->getJson(self::CHILDREN)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other);
        $this->getJson(self::CHILDREN.'/'.$student)->assertNotFound();
        $this->getJson($resultUrl)->assertNotFound();
        $this->sign($unlinked);
        $this->getJson(self::CHILDREN.'?admission_no='.$overview->json('data.student.admission_no'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CHILDREN.'/'.$student)->assertNotFound();
        $this->getJson($resultUrl)->assertNotFound();

        // Verify a failed notification attempt leaves populated academic and finance records untouched.
        $this->sign($this->office);
        $this->postJson(self::API.'/portal-office/announcements', [
            'title' => 'Fictional isolation check', 'body' => 'Synthetic transaction boundary.', 'audience' => 'staff',
        ])->assertCreated();
        $snapshots = [];
        foreach (['fee_invoices', 'fee_payments', 'fee_payment_allocations', 'student_attendance_records', 'exam_results'] as $table) {
            $snapshots[$table] = DB::table($table)->orderBy('id')->get()->toJson();
            $this->assertNotSame('[]', $snapshots[$table]);
        }
        $failOnce = true;
        DB::listen(function (QueryExecuted $query) use (&$failOnce): void {
            if ($failOnce && preg_match('/^insert into [`"]?portal_notification_attempts/i', $query->sql)) {
                $failOnce = false;
                throw new \RuntimeException('Synthetic worker failure with populated academic and finance ledgers');
            }
        });
        $this->artisan('portal:publish-in-app')->assertSuccessful();
        $this->assertFalse($failOnce);
        $this->assertDatabaseHas('portal_notification_attempts', ['status' => 'pending', 'failure_code' => 'processing_failed']);
        foreach ($snapshots as $table => $snapshot) {
            $this->assertSame($snapshot, DB::table($table)->orderBy('id')->get()->toJson());
        }
    }

    private function actor(string $name, string $role): User
    {
        $account = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase8.example.test',
            'password' => 'Synthetic fixture passphrase only!', 'is_active' => true]);
        $account->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $account->refresh();
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $user->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }

    private function id(string $path, array $data): int
    {
        return (int) $this->postJson(self::API.$path, $data)->assertCreated()->json('data.id');
    }

    private function student(string $name, bool $active = true): int
    {
        $student = $this->id('/students', ['name' => 'Fictional '.$name, 'date_of_birth' => '2016-05-01']);
        if ($active) {
            DB::table('students')->where('school_id', $this->school->id)->where('id', $student)->update(['status' => 'active']);
        }

        return $student;
    }

    private function relationship(int $student, int $guardian, bool $verify): int
    {
        $linkUrl = "/students/{$student}/guardians";
        $id = $this->id($linkUrl, ['guardian_id' => $guardian, 'relationship' => 'mother']);
        if ($verify) {
            $this->postJson(self::API.$linkUrl.'/'.$id.'/verify', ['reason' => 'Fictional record confirmed', 'method' => 'school_record'])->assertOk();
        }

        return $id;
    }

    private function bind(User $user, int $student): int
    {
        return (int) $this->postJson(self::IDENTITIES, ['user_id' => $user->id, 'student_id' => $student, 'reason' => 'Fictional in-person verification'])->assertCreated()->json('data.id');
    }
}
