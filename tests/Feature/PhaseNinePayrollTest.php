<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Payroll\PayrollAccess;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseNinePayrollTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/payroll';

    private const MONTH = '2028-04';

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2028-04-30T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
    }

    public function test_monthly_payroll_keeps_final_obligation_payment_and_frozen_payslip_separate(): void
    {
        $maker = $this->actor('maker', [PayrollAccess::VIEW, PayrollAccess::CONFIGURE, PayrollAccess::PREPARE, PayrollAccess::APPROVE, PayrollAccess::PAYSLIP_VIEW]);
        $reviewer = $this->actor('reviewer', [PayrollAccess::VIEW, PayrollAccess::APPROVE, PayrollAccess::PAYSLIP_VIEW]);
        $cashier = $this->actor('cashier', [PayrollAccess::VIEW, PayrollAccess::RECORD_PAYMENT]);
        $outside = $this->actor('payroll-outsider', []);
        $staff = $this->staff('P9-001');
        $this->getJson(self::API.'/report?month='.self::MONTH)->assertUnauthorized();

        $this->sign($maker);
        $this->getJson(self::API.'/options?q=P9-001')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.staff.0.id', $staff);
        $allowance = $this->createComponentFixture('HRA', 'Fictional housing', 'allowance');
        $deduction = $this->createComponentFixture('DEMO-TAX', 'Fictional configurable deduction', 'deduction');
        $items = [['component_id' => $allowance, 'amount_paisa' => 500000], ['component_id' => $deduction, 'amount_paisa' => 200000]];
        $terms = ['staff_id' => $staff, 'starts_on' => '2028-04-01', 'base_paisa' => 5000000, 'items' => $items];
        $structure = $this->postJson(self::API.'/structures', $terms)->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
        $this->postJson(self::API.'/structures', $terms)->assertOk()->assertJsonPath('data.id', $structure);
        $this->postJson(self::API.'/structures', array_replace($terms, ['starts_on' => '2028-05-01', 'base_paisa' => 6000000]))
            ->assertCreated();
        $this->patchJson(self::API.'/components/'.$allowance, ['name' => 'Later display name', 'is_active' => false])->assertOk();

        $period = ['staff_id' => $staff, 'month' => self::MONTH];
        $draft = $this->postJson(self::API.'/runs', $period)->assertCreated()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.structure_id', $structure)->assertJsonPath('data.net_paisa', 5300000)
            ->assertJsonPath('data.items.0.name', 'Fictional housing')->assertJsonPath('data.paid_on', null)->json('data');
        $url = self::API.'/runs/'.$draft['id'];
        $this->postJson(self::API.'/runs', $period)->assertOk()->assertJsonPath('data.id', $draft['id']);
        $this->getJson(self::API.'/runs?month='.self::MONTH.'&staff_id='.$staff)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::API.'/report?month='.self::MONTH)->assertOk()->assertJsonPath('data.finalized_count', 0)->assertJsonPath('data.net_paisa', 0);
        $this->getJson($url.'/payslip')->assertNotFound();
        $sent = $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()
            ->assertJsonPath('data.status', 'submitted')->json('data');
        $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()->assertJsonPath('data.version', $sent['version']);
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertForbidden();

        $this->sign($outside);
        $this->getJson($url)->assertForbidden();
        $this->getJson($url.'/payslip')->assertForbidden();
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertForbidden();

        $this->sign($reviewer);
        $final = $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertOk()
            ->assertJsonPath('data.status', 'finalized')->assertJsonPath('data.payment_status', 'unpaid')->json('data');
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertOk()->assertJsonPath('data.version', $final['version']);
        $this->getJson(self::API.'/report?month='.self::MONTH)->assertOk()->assertJsonPath('data.outstanding_paisa', 5300000);
        $pdf = $this->get($url.'/payslip')->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $payment = ['expected_version' => $final['version'], 'paid_on' => '2028-04-30', 'reference' => 'VOUCHER-P9-01'];
        $this->postJson($url.'/record-payment', $payment)->assertForbidden();

        $this->sign($cashier);
        $this->postJson($url.'/record-payment', array_replace($payment, ['paid_on' => '2028-04-29']))->assertUnprocessable();
        $paid = $this->postJson($url.'/record-payment', $payment)->assertOk()->assertJsonPath('data.status', 'finalized')
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.payment_reference', 'VOUCHER-P9-01')->json('data');
        $this->postJson($url.'/record-payment', $payment)->assertOk()->assertJsonPath('data.version', $paid['version']);
        $this->postJson($url.'/record-payment', array_replace($payment, ['reference' => 'VOUCHER-P9-02']))->assertConflict();
        $this->getJson($url.'/payslip')->assertForbidden();
        $this->getJson(self::API.'/report?month='.self::MONTH.'&staff_id='.$staff)->assertOk()->assertJsonPath('data.finalized_count', 1)
            ->assertJsonPath('data.net_paisa', 5300000)->assertJsonPath('data.paid_paisa', 5300000)->assertJsonPath('data.outstanding_paisa', 0);

        $this->assertDatabaseCount('payroll_runs', 1);
        $this->assertDatabaseCount('payroll_amount_revisions', 1);
        $this->assertDatabaseCount('payroll_payment_records', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payroll.payment_recorded', 'actor_id' => $cashier->id]);
        try {
            StudentData::insert('payroll_runs', $this->school->id, $period + ['created_by' => $maker->id]);
            $this->fail('The database accepted a second payroll for the same staff member and month.');
        } catch (QueryException) {
            $this->assertDatabaseCount('payroll_runs', 1);
        }
    }

    public function test_stale_structures_require_return_and_explicit_refresh_and_cross_school_scope_stays_closed(): void
    {
        $maker = $this->actor('edit-maker', [PayrollAccess::VIEW, PayrollAccess::PREPARE, PayrollAccess::CONFIGURE]);
        $reviewer = $this->actor('edit-reviewer', [PayrollAccess::VIEW, PayrollAccess::APPROVE, PayrollAccess::PAYSLIP_VIEW]);
        $otherSchool = School::query()->create(['code' => 'P9-OTHER', 'name' => 'Unrelated fictional school']);
        $outside = $this->actor('edit-outsider', [PayrollAccess::VIEW, PayrollAccess::APPROVE, PayrollAccess::PAYSLIP_VIEW], $otherSchool);
        $staff = $this->staff('P9-002');
        $self = $this->staff('P9-SELF', $maker->id);
        $this->sign($maker);
        $terms = ['staff_id' => $staff, 'starts_on' => '2028-04-01', 'base_paisa' => 1000000, 'items' => []];
        $this->postJson(self::API.'/structures', array_replace($terms, ['staff_id' => $self]))->assertForbidden();
        $deduction = $this->createComponentFixture('LATE', 'Synthetic deduction', 'deduction');
        $this->postJson(self::API.'/structures', array_replace($terms, ['items' => [['component_id' => $deduction, 'amount_paisa' => 1000000]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        foreach ([true, '1000000', 5.01] as $money) {
            $this->postJson(self::API.'/structures', array_replace($terms, ['base_paisa' => $money]))
                ->assertUnprocessable()->assertJsonValidationErrors('base_paisa');
        }
        $this->postJson(self::API.'/structures', array_replace($terms, ['starts_on' => '2028-04-02']))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $structure = $this->postJson(self::API.'/structures', $terms)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/runs', ['staff_id' => $staff, 'month' => '2028-05'])->assertUnprocessable();
        $draft = $this->postJson(self::API.'/runs', ['staff_id' => $staff, 'month' => self::MONTH])->assertCreated()->json('data');
        $url = self::API.'/runs/'.$draft['id'];
        $sent = $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()->json('data');
        $this->postJson(self::API.'/structures', array_replace($terms, ['base_paisa' => 1500000]))->assertConflict();
        $replacement = $this->postJson(self::API.'/structures', array_replace($terms,
            ['base_paisa' => 1500000, 'expected_structure_id' => $structure]))->assertCreated()->assertJsonPath('data.version', 2)->json('data.id');

        $this->sign($outside);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/payslip')->assertNotFound();
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertNotFound();
        $this->getJson(self::API.'/report?month='.self::MONTH.'&staff_id='.$staff)->assertNotFound();

        $this->sign($reviewer);
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertConflict();
        $returned = $this->postJson($url.'/return', ['expected_version' => $sent['version'], 'reason' => 'Fictional salary revision review'])
            ->assertOk()->assertJsonPath('data.status', 'draft')->json('data');
        $this->postJson($url.'/return', ['expected_version' => $sent['version'], 'reason' => 'Fictional salary revision review'])
            ->assertOk()->assertJsonPath('data.version', $returned['version']);
        $this->assertDatabaseHas('payroll_returns', ['run_id' => $draft['id'], 'reviewed_by' => $reviewer->id]);

        $this->sign($maker);
        $this->postJson($url.'/submit', ['expected_version' => $returned['version']])->assertConflict();
        $refreshed = $this->postJson($url.'/refresh', ['expected_version' => $returned['version']])->assertOk()
            ->assertJsonPath('data.structure_id', $replacement)->assertJsonPath('data.amount_revision', 2)
            ->assertJsonPath('data.net_paisa', 1500000)->json('data');
        $this->postJson($url.'/refresh', ['expected_version' => $returned['version']])->assertOk()->assertJsonPath('data.version', $refreshed['version']);
        $this->assertDatabaseHas('payroll_amount_revisions', ['run_id' => $draft['id'], 'revision' => 1, 'net_paisa' => 1000000]);
        $sent = $this->postJson($url.'/submit', ['expected_version' => $refreshed['version']])->assertOk()->json('data');

        $this->sign($reviewer);
        $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertOk()
            ->assertJsonPath('data.net_paisa', 1500000);
        $this->getJson(self::API.'/report?month=2028-03')->assertOk()->assertJsonPath('data.net_paisa', 0);
        $this->assertDatabaseCount('payroll_runs', 1);
        $this->assertDatabaseCount('payroll_amount_revisions', 2);
        $this->assertDatabaseCount('payroll_payment_records', 0);
    }

    private function staff(string $no, ?int $user = null): int
    {
        return StudentData::insert('staff', $this->school->id, ['employee_no' => $no, 'name' => 'Fictional staff '.$no, 'user_id' => $user]);
    }

    private function createComponentFixture(string $code, string $name, string $kind): int
    {
        return $this->postJson(self::API.'/components', ['code' => $code, 'name' => $name, 'kind' => $kind])
            ->assertCreated()->json('data.id');
    }

    public function test_employment_date_is_rechecked_and_only_explicit_payroll_deductions_apply(): void
    {
        $maker = $this->actor('dated-maker', [PayrollAccess::VIEW, PayrollAccess::CONFIGURE, PayrollAccess::PREPARE]);
        $reviewer = $this->actor('dated-reviewer', [PayrollAccess::VIEW, PayrollAccess::APPROVE]);
        $staff = $this->staff('P9-DATED');
        $detail = StudentData::insert('hr_staff_details', $this->school->id, ['staff_id' => $staff, 'hired_on' => '2028-04-01']);
        $this->sign($maker);
        $allowance = $this->createComponentFixture('MEAL', 'Fictional meal allowance', 'allowance');
        $deduction = $this->createComponentFixture('FIXED', 'Fictional fixed deduction', 'deduction');
        $additional = $this->createComponentFixture('LEAVE-DEMO', 'Fictional manually assessed unpaid leave deduction', 'deduction');
        $this->postJson(self::API.'/structures', [
            'staff_id' => $staff, 'starts_on' => '2028-01-01', 'base_paisa' => 5000000,
            'items' => [['component_id' => $allowance, 'amount_paisa' => 500000],
                ['component_id' => $deduction, 'amount_paisa' => 200000], ['component_id' => $additional, 'amount_paisa' => 125000]],
        ])->assertCreated();
        $this->postJson(self::API.'/runs', ['staff_id' => $staff, 'month' => '2028-03'])->assertUnprocessable()
            ->assertJsonValidationErrors('month');
        $this->assertDatabaseCount('payroll_runs', 0);
        $draft = $this->postJson(self::API.'/runs', ['staff_id' => $staff, 'month' => self::MONTH])->assertCreated()
            ->assertJsonPath('data.deductions_paisa', 325000)->assertJsonPath('data.net_paisa', 5175000)->json('data');
        $url = self::API.'/runs/'.$draft['id'];
        $submitted = $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()->json('data');
        StudentData::update('hr_staff_details', $this->school->id, $detail, ['hired_on' => '2028-05-01']);
        $this->sign($reviewer);
        $this->postJson($url.'/finalize', ['expected_version' => $submitted['version']])->assertUnprocessable()
            ->assertJsonValidationErrors('month');
        $this->getJson($url)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.net_paisa', 5175000);
        $this->getJson(self::API.'/report?month='.self::MONTH)->assertOk()->assertJsonPath('data.net_paisa', 0);
    }

    private function actor(string $name, array $permissions, ?School $school = null): User
    {
        $school ??= $this->school;
        $role = $school->roles()->create(['slug' => $name, 'name' => 'Fictional '.$name, 'is_system' => false]);
        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['label' => $permission]));
        }
        $actor = $school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase9.example.test',
            'password' => 'Synthetic test passphrase only!', 'is_active' => true]);
        $actor->roles()->attach($role);

        return $actor;
    }

    private function sign(User $actor): void
    {
        $this->flushSession();
        $actor->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }
}
