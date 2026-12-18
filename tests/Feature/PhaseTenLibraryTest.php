<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseTenLibraryTest extends TestCase
{
    use RefreshDatabase;

    private const LIBRARY = '/api/v1/library';

    private School $school;

    private User $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2028-12-01T10:00:00Z'));
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->school = AccessCatalog::initialize();
        $this->office = $this->user($this->school, 'office');
        $this->office->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
    }

    public function test_real_http_circulation_freezes_policy_deduplicates_issue_and_returns_with_exact_fine(): void
    {
        $this->sign($this->office);
        $student = $this->student('Fictional reader', 'SYN-1', true);
        $inactive = $this->student('Fictional former student', 'SYN-2', false);
        $book = $this->postJson(self::LIBRARY.'/books', ['title' => 'Fictional botany', 'author' => 'Fixture author', 'isbn' => 'TEST-1'])
            ->assertCreated()->json('data.id');
        $copy = $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'copy-A1', 'shelf' => 'Science'])
            ->assertCreated()->assertJsonPath('data.accession', 'COPY-A1')->assertJsonPath('data.available', true)->json('data.id');
        $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'COPY-A1'])->assertUnprocessable();
        $this->getJson(self::LIBRARY.'/books?q=botany')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::LIBRARY.'/borrowers?kind=student')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $student);
        $issue = ['copy_id' => $copy, 'borrower_kind' => 'student', 'borrower_id' => $student, 'client_key' => (string) Str::uuid()];
        $this->postJson(self::LIBRARY.'/loans', $issue)->assertConflict();
        $this->putJson(self::LIBRARY.'/policy', ['expected_version' => 0, 'loan_days' => 7, 'daily_fine_paisa' => 1250, 'fine_cap_paisa' => 2500, 'student_open_limit' => 2, 'staff_open_limit' => 3,
            'lost_charge_paisa' => 65000, 'damaged_charge_paisa' => 15000])
            ->assertCreated()->assertJsonPath('data.version', 1);
        $this->postJson(self::LIBRARY.'/loans', array_replace($issue, ['borrower_id' => $inactive]))->assertNotFound();
        $loan = $this->postJson(self::LIBRARY.'/loans', $issue)->assertCreated()
            ->assertJsonPath('data.due_on', '2028-12-08')->assertJsonPath('data.status', 'open')->json('data.id');
        $this->postJson(self::LIBRARY.'/loans', $issue)->assertOk()->assertJsonPath('data.id', $loan);
        $this->postJson(self::LIBRARY.'/loans', array_replace($issue, ['client_key' => (string) Str::uuid()]))->assertConflict();
        $this->patchJson(self::LIBRARY.'/copies/'.$copy, ['is_active' => false, 'expected_version' => 1])->assertConflict();
        $this->patchJson(self::LIBRARY.'/books/'.$book, ['title' => 'Fictional botany', 'author' => 'Fixture author', 'is_active' => false, 'expected_version' => 1])->assertConflict();
        $this->getJson(self::LIBRARY.'/copies?status=available')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson(self::LIBRARY.'/policy', ['expected_version' => 1, 'loan_days' => 10, 'daily_fine_paisa' => 6000, 'fine_cap_paisa' => 50000, 'student_open_limit' => 2, 'staff_open_limit' => 3,
            'lost_charge_paisa' => 65000, 'damaged_charge_paisa' => 15000])
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->putJson(self::LIBRARY.'/policy', ['expected_version' => 1, 'loan_days' => 11, 'daily_fine_paisa' => 0, 'fine_cap_paisa' => 0, 'student_open_limit' => 2, 'staff_open_limit' => 3,
            'lost_charge_paisa' => 65000, 'damaged_charge_paisa' => 15000])->assertConflict();

        // The return date must use the school clock; this is already Dec 11 in Karachi.
        $this->travelTo(CarbonImmutable::parse('2028-12-10T20:00:00Z'));
        $this->getJson(self::LIBRARY.'/loans?status=overdue')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.id', $loan)->assertJsonPath('data.0.late_days', 3);
        $this->postJson(self::LIBRARY.'/loans/'.$loan.'/return')->assertOk()
            ->assertJsonPath('data.status', 'returned')->assertJsonPath('data.returned_on', '2028-12-11')
            ->assertJsonPath('data.late_days', 3)->assertJsonPath('data.assessed_fine_paisa', 2500);
        $this->postJson(self::LIBRARY.'/loans/'.$loan.'/return')->assertOk()->assertJsonPath('data.assessed_fine_paisa', 2500);
        $this->getJson(self::LIBRARY.'/loans?status=overdue')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('fee_invoices', 0);
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'library.loan.returned')->count());
        $this->getJson(self::LIBRARY.'/copies?status=available')->assertOk()->assertJsonPath('data.0.id', $copy);
        $employee = StudentData::insert('staff', $this->school->id, ['employee_no' => 'STAFF-X', 'name' => 'Fictional staff borrower']);
        $this->postJson(self::LIBRARY.'/loans', array_replace($issue, ['borrower_kind' => 'staff', 'borrower_id' => $employee, 'client_key' => (string) Str::uuid()]))
            ->assertCreated()->assertJsonPath('data.borrower_reference', 'STAFF-X')->assertJsonPath('data.due_on', '2028-12-21');
        $this->assertDatabaseCount('library_loans', 2);
    }

    public function test_library_permissions_school_scope_and_database_open_copy_constraint(): void
    {
        $foreign = School::query()->create(['code' => 'FOREIGN-P10', 'name' => 'Fictional other school']);
        $outside = $this->user($foreign, 'foreign');
        $this->grant($outside, 'foreign', ['library.view', 'library.manage']);
        $viewOnly = $this->user($this->school, 'reader');
        $this->grant($viewOnly, 'reader', ['library.view']);
        $clerk = $this->user($this->school, 'clerk');
        $this->grant($clerk, 'clerk', ['library.view', 'library.manage']);
        $standard = $this->user($this->school, 'standard');

        $this->sign($this->office);
        $staff = StudentData::insert('staff', $this->school->id, ['employee_no' => 'FICT-SCOPED', 'name' => 'Fictional staff Member']);
        $book = $this->postJson(self::LIBRARY.'/books', ['title' => 'Fictional geography', 'author' => 'Fixture author'])->assertCreated()->json('data.id');
        $copy = $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'ONE'])->assertCreated()->json('data.id');
        $policy = ['expected_version' => 0, 'loan_days' => 5, 'daily_fine_paisa' => 0, 'fine_cap_paisa' => 0, 'student_open_limit' => 2, 'staff_open_limit' => 3,
            'lost_charge_paisa' => 65000, 'damaged_charge_paisa' => 15000];
        $this->putJson(self::LIBRARY.'/policy', $policy)->assertCreated();
        $issue = ['copy_id' => $copy, 'borrower_kind' => 'staff', 'borrower_id' => $staff, 'client_key' => (string) Str::uuid()];
        $loan = $this->postJson(self::LIBRARY.'/loans', $issue)->assertCreated()->json('data.id');

        $this->sign($standard);
        $this->getJson(self::LIBRARY.'/books')->assertForbidden();
        $this->postJson(self::LIBRARY.'/loans', [])->assertForbidden();
        $this->sign($viewOnly);
        $this->getJson(self::LIBRARY.'/books')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::LIBRARY.'/loans', $issue)->assertForbidden();
        $this->getJson(self::LIBRARY.'/borrowers?kind=staff')->assertForbidden();
        $this->sign($clerk);
        $this->putJson(self::LIBRARY.'/policy', array_replace($policy, ['expected_version' => 1]))->assertForbidden();
        $this->sign($outside);
        $this->getJson(self::LIBRARY.'/loans')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'OTHER'])->assertNotFound();
        $this->postJson(self::LIBRARY.'/loans/'.$loan.'/return')->assertNotFound();
        $this->postJson(self::LIBRARY.'/loans/'.$loan.'/incident', ['condition' => 'lost', 'reason' => 'Fictional outside school'])
            ->assertNotFound();
        $this->postJson(self::LIBRARY.'/loans/999999999999999999999999/return')->assertNotFound();
        $this->postJson(self::LIBRARY.'/loans', $issue)->assertNotFound();

        $stored = (array) DB::table('library_loans')->where('id', $loan)->first();
        unset($stored['id'], $stored['open_copy_id']);
        $stored['client_key'] = (string) Str::uuid();
        try {
            DB::table('library_loans')->insert($stored);
            $this->fail('Duplicate open copy bypassed the database constraint');
        } catch (QueryException $error) {
            $this->assertStringContainsString('open_copy', $error->getMessage());
        }
        $this->assertDatabaseCount('library_loans', 1);
    }

    public function test_policy_limits_and_immutable_outcomes_freeze_incident_charges_and_record_recovery(): void
    {
        $this->sign($this->office);
        $student = $this->student('Fictional borrowing limit', 'LIB-LIMIT', true);
        $staff = StudentData::insert('staff', $this->school->id, ['employee_no' => 'FIC-LIM-01', 'name' => 'Fictional staff borrower']);
        $book = $this->postJson(self::LIBRARY.'/books', ['title' => 'Fictional circulation history', 'author' => 'Synthetic fixture'])->assertCreated()->json('data.id');
        $copies = [];
        foreach (range(1, 4) as $sequence) {
            $copies[] = $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'FIC-INC-'.$sequence])->assertCreated()->json('data.id');
        }
        $policy = ['expected_version' => 0, 'loan_days' => 7, 'daily_fine_paisa' => 500, 'fine_cap_paisa' => 1000,
            'student_open_limit' => 1, 'staff_open_limit' => 2, 'lost_charge_paisa' => 95000, 'damaged_charge_paisa' => 25000];
        $this->putJson(self::LIBRARY.'/policy', array_replace($policy, ['lost_charge_paisa' => '95000']))->assertUnprocessable()
            ->assertJsonValidationErrors('lost_charge_paisa');
        $this->putJson(self::LIBRARY.'/policy', $policy)->assertCreated()->assertJsonPath('data.student_open_limit', 1);
        $issue = fn (int $copy, int $borrower, string $kind = 'student') => $this->postJson(self::LIBRARY.'/loans', [
            'copy_id' => $copy, 'borrower_kind' => $kind, 'borrower_id' => $borrower, 'client_key' => (string) Str::uuid(),
        ]);
        $lost = $issue($copies[0], $student)->assertCreated()->json('data.id');
        $issue($copies[1], $student)->assertConflict();
        $damaged = $issue($copies[1], $staff, 'staff')->assertCreated()->json('data.id');
        $issue($copies[2], $staff, 'staff')->assertCreated();
        $issue($copies[3], $staff, 'staff')->assertConflict();

        $this->putJson(self::LIBRARY.'/policy', array_replace($policy, ['expected_version' => 1, 'lost_charge_paisa' => 50000, 'damaged_charge_paisa' => 0]))
            ->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2028-12-10T20:00:00Z'));
        $lostPath = self::LIBRARY.'/loans/'.$lost.'/incident';
        $lostEvidence = ['condition' => 'lost', 'reason' => 'Fictional copy reported missing.'];
        $this->postJson($lostPath, $lostEvidence)->assertOk()->assertJsonPath('data.status', 'lost')->assertJsonPath('data.returned_on', null)
            ->assertJsonPath('data.closed_on', '2028-12-11')->assertJsonPath('data.assessed_incident_paisa', 95000)
            ->assertJsonPath('data.assessed_fine_paisa', 1000);
        $this->postJson($lostPath, $lostEvidence)->assertOk()->assertJsonPath('data.assessed_incident_paisa', 95000);
        $this->postJson($lostPath, array_replace($lostEvidence, ['condition' => 'damaged']))->assertConflict();
        $this->postJson(self::LIBRARY.'/loans/'.$lost.'/return')->assertConflict();
        $this->postJson(self::LIBRARY.'/loans/'.$damaged.'/incident', ['condition' => 'damaged', 'reason' => 'Fictional damaged cover.'])
            ->assertOk()->assertJsonPath('data.status', 'damaged')->assertJsonPath('data.returned_on', '2028-12-11')
            ->assertJsonPath('data.assessed_incident_paisa', 25000);
        $this->getJson(self::LIBRARY.'/loans?status=lost')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::LIBRARY.'/loans?status=damaged')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::LIBRARY.'/loans?status=returned')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::LIBRARY.'/copies?status=available')->assertOk()->assertJsonPath('meta.total', 1);
        $issue($copies[0], $student)->assertConflict(); // Lost copy is quarantined, even though borrower was released.
        $issue($copies[3], $student)->assertCreated(); // Incident closure freed the borrower's place.

        $restoration = ['expected_version' => 2, 'reason' => 'Fictional recovery after shelf check.'];
        $restorePath = self::LIBRARY.'/copies/'.$copies[0].'/restore';
        $this->postJson($restorePath, array_replace($restoration, ['expected_version' => 1]))->assertConflict();
        $this->postJson($restorePath, $restoration)->assertOk()->assertJsonPath('data.condition_status', 'good')
            ->assertJsonPath('data.available', true)->assertJsonPath('data.version', 3);
        $this->postJson($restorePath, $restoration)->assertOk();
        $this->getJson(self::LIBRARY.'/loans?status=lost')->assertOk()->assertJsonPath('data.0.restored_on', '2028-12-11')
            ->assertJsonPath('data.0.assessed_incident_paisa', 95000);
        $reader = $this->user($this->school, 'incident-reader');
        $this->grant($reader, 'incident-reader', ['library.view']);
        $this->sign($reader);
        $this->getJson(self::LIBRARY.'/loans?status=lost')->assertOk()->assertJsonPath('data.0.incident_reason', null)
            ->assertJsonPath('data.0.restoration_reason', null);
        $this->postJson($restorePath, $restoration)->assertForbidden();
        $this->assertDatabaseCount('library_loan_incidents', 2);
        $this->assertDatabaseCount('library_copy_restorations', 1);
        $this->assertDatabaseCount('fee_invoices', 0);
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'library.loan.lost', 'subject_id' => $lost]);
    }

    public function test_legacy_policy_can_close_preexisting_loan_without_inventing_assessment(): void
    {
        $this->sign($this->office);
        $student = $this->student('Fictional migrated borrower', 'LIB-OLD', true);
        $book = $this->postJson(self::LIBRARY.'/books', ['title' => 'Fictional migrated title', 'author' => 'Fixture author'])->assertCreated()->json('data.id');
        $copy = $this->postJson(self::LIBRARY.'/copies', ['book_id' => $book, 'accession' => 'LEGACY-1'])->assertCreated()->json('data.id');
        $policy = StudentData::insert('library_policies', $this->school->id, ['version' => 1, 'loan_days' => 7,
            'daily_fine_paisa' => 100, 'fine_cap_paisa' => 500, 'created_by' => $this->office->id]);
        $this->getJson(self::LIBRARY.'/policy')->assertOk()->assertJsonPath('data.student_open_limit', null);
        $this->postJson(self::LIBRARY.'/loans', ['copy_id' => $copy, 'borrower_kind' => 'student', 'borrower_id' => $student,
            'client_key' => (string) Str::uuid()])->assertConflict();
        $old = StudentData::insert('library_loans', $this->school->id, ['copy_id' => $copy, 'student_id' => $student, 'policy_id' => $policy,
            'book_title' => 'Fictional migrated title', 'copy_accession' => 'LEGACY-1', 'borrower_name' => 'Fictional migrated borrower',
            'borrower_reference' => 'LIB-OLD', 'client_key' => (string) Str::uuid(), 'issued_on' => '2028-11-20', 'due_on' => '2028-11-27',
            'issued_by' => $this->office->id]);
        $this->postJson(self::LIBRARY.'/loans/'.$old.'/incident', ['condition' => 'lost', 'reason' => 'Fictional historic missing copy'])
            ->assertOk()->assertJsonPath('data.assessed_incident_paisa', null)->assertJsonPath('data.assessed_fine_paisa', 400);
    }

    private function user(School $school, string $slug): User
    {
        return $school->users()->create(['name' => 'Fictional '.$slug, 'email' => $slug.'@phase10-library.example.test',
            'password' => 'Synthetic library test only!', 'is_active' => true])->refresh();
    }

    private function grant(User $actor, string $slug, array $permissions): void
    {
        $role = $actor->school->roles()->create(['slug' => $slug, 'name' => 'Fictional '.$slug, 'is_system' => false]);
        foreach ($permissions as $name) {
            $role->permissions()->attach(Permission::query()->where('name', $name)->value('id'));
        }
        $actor->roles()->attach($role);
    }

    private function sign(User $actor): void
    {
        $actor->refresh();
        $this->flushSession()->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }

    private function student(string $name, string $ref, bool $active): int
    {
        $id = (int) $this->postJson('/api/v1/students', ['name' => $name, 'date_of_birth' => '2015-02-03'])->assertCreated()->json('data.id');
        StudentData::update('students', $this->school->id, $id, ['admission_no' => $ref, 'status' => $active ? 'active' : 'inactive']);

        return $id;
    }
}
