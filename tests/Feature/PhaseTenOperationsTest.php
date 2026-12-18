<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Operations\OperationsAccess as Ops;
use App\Domain\Payroll\PayrollAccess;
use App\Domain\Payroll\PayrollLedger;
use App\Domain\Students\StudentData as Data;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseTenOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/operations';

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2028-05-10T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
    }

    public function test_expense_review_and_linked_reversal_reconcile_without_duplicate_facts(): void
    {
        $maker = $this->actor('ops-maker', [Ops::EXPENSES, Ops::RECORD, Ops::APPROVE]);
        $reviewer = $this->actor('ops-reviewer', [Ops::EXPENSES, Ops::APPROVE]);
        $outside = $this->actor('ops-outsider', [Ops::EXPENSES, Ops::APPROVE], $this->otherSchool());
        $this->getJson(self::API.'/expenses')->assertUnauthorized();
        $this->sign($maker);
        $categories = self::API.'/expense-categories';
        $id = $this->postJson($categories, ['code' => 'BOOKS', 'name' => 'Fictional materials'])->assertCreated()->json('data.id');
        $this->postJson($categories, ['code' => 'books', 'name' => 'Duplicate'])->assertConflict();
        $payload = ['category_id' => $id, 'effective_on' => '2028-04-30', 'description' => 'Fictional shop supplies',
            'amount_paisa' => 123456, 'payment_method' => 'bank_transfer', 'reference' => 'proof-001', 'client_key' => (string) Str::uuid()];
        $expense = self::API.'/expenses';
        $this->postJson($expense, array_replace($payload, ['amount_paisa' => '123456']))->assertUnprocessable();
        $this->postJson($expense, array_replace($payload, ['effective_on' => '2028-05-11']))->assertUnprocessable();
        $first = $this->postJson($expense, $payload)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.reference', 'PROOF-001')->json('data.id');
        $this->postJson($expense, $payload)->assertOk()->assertJsonPath('data.id', $first);
        $this->postJson($expense, array_replace($payload, ['amount_paisa' => 10]))->assertConflict();
        $this->postJson($expense, array_replace($payload, ['client_key' => (string) Str::uuid()]))->assertConflict();
        $report = self::API.'/expense-report';
        $this->getJson($report.'?month=2028-04')->assertOk()->assertJsonPath('data.net_paisa', 0);
        $decision = $expense.'/'.$first.'/decision';
        $approval = ['decision' => 'approve', 'reason' => 'Fictional receipt independently reviewed'];
        $this->postJson($decision, $approval)->assertForbidden();
        $this->sign($outside);
        $this->postJson($decision, $approval)->assertNotFound();
        $this->getJson($expense)->assertOk()->assertJsonCount(0, 'data');
        $this->sign($reviewer);
        $this->postJson($decision, $approval)->assertOk()->assertJsonPath('data.status', 'posted');
        $this->postJson($decision, $approval)->assertOk()->assertJsonPath('data.status', 'posted');
        $this->getJson($report.'?month=2028-04')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.scope', 'non_payroll_operating_expenses')->assertJsonPath('data.net_paisa', 123456);
        $this->sign($maker);
        $r = ['effective_on' => '2028-05-03', 'description' => 'Fictional supplier credit', 'reference' => 'proof-r',
            'client_key' => (string) Str::uuid()];
        $reverse = $expense.'/'.$first.'/reverse';
        $this->postJson($reverse, array_replace($r, ['effective_on' => '2028-04-29']))->assertUnprocessable();
        $rid = $this->postJson($reverse, $r)->assertCreated()->assertJsonPath('data.original_id', $first)
            ->assertJsonPath('data.amount_paisa', 123456)->json('data.id');
        $this->postJson($reverse, $r)->assertOk()->assertJsonPath('data.id', $rid);
        $this->postJson($reverse, array_replace($r, ['reference' => 'proof-r2', 'client_key' => (string) Str::uuid()]))->assertConflict();
        $this->sign($reviewer);
        $this->postJson($expense.'/'.$rid.'/decision', $approval)->assertOk()->assertJsonPath('data.status', 'posted');
        $this->getJson($report.'?month=2028-04')->assertOk()->assertJsonPath('data.net_paisa', 123456);
        $this->getJson($report.'?month=2028-05')->assertOk()->assertJsonPath('data.expenses_paisa', 0)
            ->assertJsonPath('data.reversals_paisa', 123456)->assertJsonPath('data.net_paisa', -123456)
            ->assertJsonPath('data.categories.0.category_id', $id);
        $this->assertDatabaseCount('ops_expense_entries', 2);
        $this->assertDatabaseCount('payroll_payment_records', 0);
        $this->assertDatabaseCount('fee_payments', 0);
    }

    public function test_voucher_references_cannot_duplicate_payroll_in_either_direction(): void
    {
        $maker = $this->actor('ops-pay-maker', [Ops::EXPENSES, Ops::RECORD, PayrollAccess::CONFIGURE, PayrollAccess::PREPARE,
            PayrollAccess::RECORD_PAYMENT, PayrollLedger::VIEW, PayrollLedger::ADVANCE_RECORD]);
        $reviewer = $this->actor('ops-pay-checker', [PayrollAccess::APPROVE]);
        $staff = Data::insert('staff', $this->school->id, ['name' => 'Fictional payroll staff', 'employee_no' => 'OPS-T1']);
        $this->sign($maker);
        $category = $this->postJson(self::API.'/expense-categories', ['code' => 'OPS', 'name' => 'Supplies'])->assertCreated()->json('data.id');
        $ops = ['category_id' => $category, 'effective_on' => '2028-05-09', 'description' => 'Fictional invoice',
            'amount_paisa' => 100, 'payment_method' => 'cash', 'reference' => 'OPS-PROOF', 'client_key' => (string) Str::uuid()];
        $this->postJson(self::API.'/expenses', $ops)->assertCreated();
        $payroll = '/api/v1/payroll';
        $advance = ['staff_id' => $staff, 'amount_paisa' => 500, 'disbursed_on' => '2028-04-20', 'reference' => 'ops-proof',
            'idempotency_key' => (string) Str::uuid()];
        $this->postJson($payroll.'/advances', $advance)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->postJson($payroll.'/advances', array_replace($advance, ['reference' => 'PAY-PROOF']))->assertCreated();
        $this->postJson(self::API.'/expenses', array_replace($ops, ['reference' => 'pay-proof', 'client_key' => (string) Str::uuid()]))->assertConflict();

        $this->postJson($payroll.'/structures', ['staff_id' => $staff, 'starts_on' => '2028-04-01', 'base_paisa' => 100000, 'items' => []])->assertCreated();
        $draft = $this->postJson($payroll.'/runs', ['staff_id' => $staff, 'month' => '2028-04'])->assertCreated()->json('data');
        $url = $payroll.'/runs/'.$draft['id'];
        $sent = $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()->json('data');
        $this->sign($reviewer);
        $final = $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertOk()->json('data');
        $this->sign($maker);
        $this->postJson($url.'/record-payment', ['expected_version' => $final['version'], 'paid_on' => '2028-05-10',
            'reference' => 'OPS-PROOF'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->postJson($url.'/settlements', ['amount_paisa' => 100, 'paid_on' => '2028-05-10', 'reference' => 'ops-proof',
            'idempotency_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->assertDatabaseCount('payroll_payment_records', 0);
        $this->assertDatabaseCount('payroll_settlements', 0);
        $this->getJson(self::API.'/expense-report?month=2028-05')->assertOk()->assertJsonPath('data.net_paisa', 0);
    }

    public function test_events_and_confidential_cases_use_separate_authority_and_preserve_history(): void
    {
        $admin = $this->school->users()->create(['name' => 'Fictional administrator', 'email' => 'ops-admin@example.test',
            'password' => 'Synthetic credential only!', 'is_active' => true]);
        $admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $caseActor = $this->actor('ops-case-writer', [Ops::DISCIPLINE, Ops::CASES]);
        $outside = $this->actor('ops-case-foreign', [Ops::DISCIPLINE, Ops::CASES], $this->otherSchool());
        $student = Data::insert('students', $this->school->id, ['name' => 'Fictional pupil', 'date_of_birth' => '2014-07-13',
            'admission_no' => 'FICT-1', 'identity_fingerprint' => hash('sha256', 'ops-fict'), 'status' => 'active']);
        $eventUrl = self::API.'/events';
        $this->sign($admin);
        $event = ['title' => 'Fictional event', 'starts_on' => '2028-05-20', 'ends_on' => '2028-05-20'];
        $id = $this->postJson($eventUrl, $event)->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
        $this->patchJson($eventUrl.'/'.$id, $event + ['expected_version' => 1])->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($eventUrl.'/'.$id.'/cancel', ['expected_version' => 1, 'reason' => 'Outdated'])->assertConflict();
        $this->postJson($eventUrl.'/'.$id.'/cancel', ['expected_version' => 2, 'reason' => 'Synthetic calendar update'])->assertOk();
        $this->getJson($eventUrl.'?status=cancelled&from=2028-05-01&to=2028-05-21')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseCount('school_holidays', 0);
        $discipline = self::API.'/discipline';
        $this->getJson($discipline)->assertForbidden();
        $this->sign($caseActor);
        $this->getJson($eventUrl)->assertForbidden();
        $this->getJson($discipline.'/pupils?q=FICT-1')->assertOk()->assertJsonPath('data.0.id', $student);
        $case = $this->postJson($discipline, ['student_id' => $student, 'occurred_on' => '2028-05-09', 'category' => 'Fictional incident',
            'summary' => 'Synthetic confidential narrative'])->assertCreated()->json('data.id');
        $this->getJson($discipline)->assertOk()->assertJsonMissingPath('data.0.summary');
        $path = $discipline.'/'.$case;
        $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.summary', 'Synthetic confidential narrative');
        $this->postJson($path.'/status', ['expected_version' => 1, 'action' => 'resolve', 'reason' => 'Synthetic confidential resolution'])->assertOk();
        $this->postJson($path.'/status', ['expected_version' => 1, 'action' => 'reopen', 'reason' => 'Stale synthetic revision'])->assertConflict();
        $this->postJson($path.'/status', ['expected_version' => 2, 'action' => 'reopen', 'reason' => 'Synthetic authorized follow-up'])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('history.data.1.status', 'resolved')
            ->assertJsonPath('history.data.1.reason', 'Synthetic confidential resolution');
        $this->assertStringNotContainsString('Synthetic confidential', DB::table('audit_logs')->where('action', 'like', 'operations.discipline%')->pluck('context')->implode(' '));
        $this->assertDatabaseCount('portal_notification_events', 0);
        $this->sign($outside);
        $this->getJson($path)->assertNotFound();
        $this->postJson($path.'/status', ['expected_version' => 3, 'action' => 'resolve', 'reason' => 'Synthetic unrelated school'])->assertNotFound();
    }

    public function test_vendor_and_method_evidence_is_scoped_frozen_and_exact_in_reports(): void
    {
        $maker = $this->actor('audit-evidence-maker', [Ops::EXPENSES, Ops::RECORD]);
        $reader = $this->actor('audit-evidence-reviewer', [Ops::EXPENSES, Ops::APPROVE]);
        $foreignSchool = $this->otherSchool();
        $vendor = Data::insert('inventory_vendors', $this->school->id, ['code' => 'AUDIT-V', 'name' => 'Fictional paper vendor', 'email' => 'vendor@example.test']);
        $inactive = Data::insert('inventory_vendors', $this->school->id, ['code' => 'AUDIT-I', 'name' => 'Fictional inactive vendor', 'is_active' => false]);
        $outside = Data::insert('inventory_vendors', $foreignSchool->id, ['code' => 'AUDIT-F', 'name' => 'Fictional outside vendor']);
        $base = self::API.'/expenses';
        $this->sign($maker);
        $this->getJson(self::API.'/expense-vendors')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $vendor)->assertJsonMissingPath('data.0.email');
        $category = $this->postJson(self::API.'/expense-categories', ['code' => 'AUDIT', 'name' => 'Fictional operating cost'])
            ->assertCreated()->json('data.id');
        $original = ['category_id' => $category, 'effective_on' => '2028-05-04', 'description' => 'Synthetic operating receipt',
            'amount_paisa' => 12505, 'reference' => 'AUDIT-001', 'client_key' => (string) Str::uuid()];
        $this->postJson($base, $original)->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->postJson($base, $original + ['payment_method' => 'crypto'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->postJson($base, $original + ['payment_method' => 'card', 'vendor_id' => $outside])->assertNotFound();
        $this->postJson($base, $original + ['payment_method' => 'card', 'vendor_id' => $inactive])->assertConflict();
        $payload = $original + ['payment_method' => 'card', 'vendor_id' => $vendor];
        $entry = $this->postJson($base, $payload)->assertCreated()
            ->assertJsonPath('data.payment_method', 'card')->assertJsonPath('data.vendor_name', 'Fictional paper vendor')->json('data.id');
        $this->postJson($base, array_replace($payload, ['payment_method' => 'cash']))->assertConflict();
        DB::table('inventory_vendors')->where('id', $vendor)->update(['is_active' => false, 'name' => 'Fictional renamed vendor']);
        $this->postJson($base, $payload)->assertOk()->assertJsonPath('data.vendor_name', 'Fictional paper vendor');

        $this->sign($reader);
        $this->getJson(self::API.'/expense-vendors')->assertForbidden();
        $approve = ['decision' => 'approve', 'reason' => 'Independent fictional evidence check'];
        $this->postJson($base.'/'.$entry.'/decision', $approve)->assertOk();
        $report = self::API.'/expense-report?month=2028-05';
        $this->getJson($report)->assertOk()->assertJsonPath('data.net_paisa', 12505)
            ->assertJsonPath('data.payment_methods.0.payment_method', 'card')->assertJsonPath('data.payment_methods.0.net_paisa', 12505);
        $this->sign($maker);
        $reverse = $this->postJson($base.'/'.$entry.'/reverse', ['effective_on' => '2028-05-05', 'description' => 'Fictional ledger reversal',
            'reference' => 'AUDIT-REV', 'client_key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.payment_method', 'card')->assertJsonPath('data.vendor_code', 'AUDIT-V')
            ->assertJsonPath('data.vendor_name', 'Fictional paper vendor')->json('data.id');
        $this->sign($reader);
        $this->postJson($base.'/'.$reverse.'/decision', $approve)->assertOk();
        $this->getJson($report)->assertOk()->assertJsonPath('data.expenses_paisa', 12505)
            ->assertJsonPath('data.reversals_paisa', 12505)->assertJsonPath('data.net_paisa', 0)
            ->assertJsonPath('data.payment_methods.0.net_paisa', 0)->assertJsonPath('data.categories.0.net_paisa', 0);
        $this->getJson($base.'?payment_method=card')->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('payroll_payment_records', 0);
        $this->assertDatabaseCount('payroll_settlements', 0);
        $this->assertDatabaseCount('fee_payments', 0);
    }

    public function test_legacy_expenses_remain_unclassified_and_old_request_replays_before_validation(): void
    {
        $maker = $this->actor('ops-legacy-maker', [Ops::EXPENSES, Ops::RECORD]);
        $reviewer = $this->actor('ops-legacy-reviewer', [Ops::EXPENSES, Ops::APPROVE]);
        $category = Data::insert('ops_expense_categories', $this->school->id, ['code' => 'LEG', 'name' => 'Fixture legacy category']);
        $payload = ['category_id' => $category, 'effective_on' => '2028-05-03', 'description' => 'Existing fictional receipt',
            'amount_paisa' => 97, 'reference' => 'OPS-LEGACY', 'client_key' => (string) Str::uuid()];
        ksort($payload);
        $legacy = Data::insert('ops_expense_entries', $this->school->id, $payload + ['kind' => 'expense',
            'created_by' => $maker->id, 'status' => 'posted', 'reference_claim' => $payload['reference'], 'reviewed_by' => $reviewer->id,
            'request_hash' => hash('sha256', json_encode([null, $payload], JSON_THROW_ON_ERROR))]);
        $this->sign($maker);
        $this->postJson(self::API.'/expenses', $payload)->assertOk()->assertJsonPath('data.id', $legacy)
            ->assertJsonPath('data.payment_method', null)->assertJsonPath('data.vendor_id', null);
        $this->getJson(self::API.'/expenses?payment_method=legacy_unknown')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::API.'/expense-report?month=2028-05')->assertOk()->assertJsonPath('data.payment_methods.0.payment_method', null)
            ->assertJsonPath('data.payment_methods.0.net_paisa', 97);
    }

    private function actor(string $code, array $permissions, ?School $school = null): User
    {
        $school ??= $this->school;
        $role = $school->roles()->create(['slug' => $code, 'name' => $code]);
        $role->permissions()->sync(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        $user = $school->users()->create(['name' => 'Fictional '.$code, 'email' => $code.'@example.test',
            'password' => 'Synthetic credential only!', 'is_active' => true]);
        $user->roles()->attach($role);

        return $user;
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $user->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }

    private function otherSchool(): School
    {
        return School::query()->create(['code' => 'OPS-OUTSIDE', 'name' => 'Fictional other school']);
    }
}
