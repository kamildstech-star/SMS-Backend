<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\HR\HrLeavePolicy;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseNineLeavePolicyTest extends TestCase
{
    use RefreshDatabase;

    private const HR = '/api/v1/hr';

    private School $school;

    private User $writer;

    private User $reviewer;

    private int $staff;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now('Asia/Karachi')->setDate(2028, 4, 12)->setTime(9, 0));
        $this->school = AccessCatalog::initialize();
        $role = $this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail();
        $role->permissions()->syncWithoutDetaching([Permission::query()
            ->firstOrCreate(['name' => HrLeavePolicy::MANAGE], ['label' => 'Configure leave policies'])->id]);
        $this->writer = $this->actor('leave-writer', Role::ADMINISTRATOR);
        $this->reviewer = $this->actor('leave-reviewer', Role::ADMINISTRATOR);
        $this->staff = StudentData::insert('staff', $this->school->id, ['employee_no' => 'P9L-1', 'name' => 'Synthetic employee']);
        $this->type = StudentData::insert('hr_leave_types', $this->school->id, ['code' => 'P9L', 'name' => 'Synthetic leave category']);
    }

    public function test_entitlements_require_a_grant_and_pending_days_reserve_until_independent_review(): void
    {
        $this->getJson(self::HR.'/leave-grants?year=2028')->assertUnauthorized();
        $this->sign($this->actor('leave-teacher', 'teacher'));
        $this->getJson(self::HR.'/leave-policies')->assertForbidden();
        $this->postJson(self::HR.'/leave-grants', [])->assertForbidden();

        $this->sign($this->writer);
        $policy = $this->policy(track: true, unpaid: false);
        $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-12', '2028-04-13'))
            ->assertUnprocessable()->assertJsonValidationErrors('leave_type_id');
        $this->grant(3, 0)->assertCreated()->assertJsonPath('data.version', 1);
        $this->postJson(self::HR.'/leave-requests', $this->leave('2028-12-31', '2029-01-01'))
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $id = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-12', '2028-04-13'))->assertCreated()
            ->assertJsonPath('data.policy_id', $policy)->assertJsonPath('data.charge_days', 2)->json('data.id');
        $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-14', '2028-04-15'))
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->grant(1, 1)->assertUnprocessable()->assertJsonValidationErrors('total_days');
        $this->grant(4, 0)->assertConflict();
        $this->getJson(self::HR.'/leave-grants?year=2028')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.pending_days', 2)->assertJsonPath('data.0.approved_days', 0)->assertJsonPath('data.0.remaining_days', 1);

        $this->review($id, 'rejected')->assertForbidden();
        $this->sign($this->reviewer);
        $this->review($id, 'rejected')->assertOk();
        $this->getJson(self::HR.'/leave-grants?year=2028')->assertOk()->assertJsonPath('data.0.remaining_days', 3);
        $new = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-12', '2028-04-14'))->assertCreated()->json('data.id');
        $this->sign($this->writer);
        $this->review($new, 'approved')->assertOk()->assertJsonPath('data.charge_days', 3);
        $this->grant(4, 1)->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.approved_days', 3)->assertJsonPath('data.pending_days', 0)->assertJsonPath('data.remaining_days', 1);
        $this->assertDatabaseCount('hr_leave_grant_revisions', 2);
        $this->assertDatabaseCount('hr_staff_attendance', 0);
    }

    public function test_frozen_unpaid_policy_uses_only_approved_days_and_exact_per_month_rounding(): void
    {
        $this->sign($this->writer);
        $legacy = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-15', '2028-04-15'))
            ->assertCreated()->assertJsonPath('data.policy_id', null)->json('data.id');
        $d = ['leave_type_id' => $this->type, 'effective_on' => '2028-04-12', 'track_balance' => false, 'is_unpaid' => true];
        $this->postJson(self::HR.'/leave-policies', $d)->assertUnprocessable()->assertJsonValidationErrors('base_divisor');
        $this->postJson(self::HR.'/leave-policies', array_replace($d, ['effective_on' => '2028-04-11', 'base_divisor' => 8]))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_on');
        $policy = $this->policy(track: false, unpaid: true, divisor: 8);
        $this->postJson(self::HR.'/leave-policies', array_replace($d, ['base_divisor' => 20]))->assertConflict();
        $a = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-29', '2028-05-01'))
            ->assertCreated()->assertJsonPath('data.charge_days', 3)->json('data.id');
        $b = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-27', '2028-04-27'))->assertCreated()->json('data.id');
        $this->postJson(self::HR.'/leave-policies', array_replace($d, ['effective_on' => '2028-04-30', 'base_divisor' => 20]))->assertConflict();
        $service = app(HrLeavePolicy::class);
        $this->assertSame([], $service->payrollDeductions($this->school->id, $this->staff, '2028-04', 3_000_004));

        $this->sign($this->reviewer);
        $this->review($legacy, 'approved')->assertOk()->assertJsonPath('data.policy_id', null);
        $this->review($b, 'approved')->assertOk();
        $this->review($a, 'approved')->assertOk();
        $this->getJson(self::HR.'/leave-policies?leave_type_id='.$this->type)->assertOk()->assertJsonPath('data.0.base_divisor', 8);
        $this->assertSame([[
            'component_id' => null, 'code' => 'UNPAID-LEAVE-'.$policy, 'name' => 'Unpaid leave',
            'kind' => 'deduction', 'amount_paisa' => 1_125_002, 'source' => 'approved_unpaid_leave',
            'source_policy_id' => $policy, 'source_request_ids' => [$a, $b], 'source_calendar_days' => 3, 'source_divisor' => 8,
        ]], $service->payrollDeductions($this->school->id, $this->staff, '2028-04', 3_000_004));
        $may = $service->payrollDeductions($this->school->id, $this->staff, '2028-05-01', 3_000_004);
        $this->assertSame(375_001, $may[0]['amount_paisa']);
        $this->assertSame([$a], $may[0]['source_request_ids']);
        $this->assertSame([], $service->payrollDeductions($this->school->id, $this->staff, '2028-06', 3_000_004));

        $this->postJson(self::HR.'/leave-policies', array_replace($d, ['effective_on' => '2028-05-02', 'base_divisor' => 30]))
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->assertSame($may, $service->payrollDeductions($this->school->id, $this->staff, '2028-05', 3_000_004));
        $this->assertDatabaseCount('hr_leave_policy_snapshots', 2);
        $this->assertDatabaseCount('payroll_runs', 0);
    }

    public function test_unsigned_historical_payroll_is_not_changed_by_late_leave_approval(): void
    {
        $this->sign($this->writer);
        $this->policy(track: false, unpaid: true, divisor: 30);
        $id = $this->postJson(self::HR.'/leave-requests', $this->leave('2028-04-20', '2028-04-21'))->assertCreated()->json('data.id');
        StudentData::insert('payroll_runs', $this->school->id, [
            'staff_id' => $this->staff, 'month' => '2028-04', 'status' => 'finalized', 'created_by' => $this->writer->id,
            'submitted_by' => $this->writer->id, 'finalized_by' => $this->reviewer->id, 'finalized_at' => now(), 'finalized_on' => '2028-04-12',
        ]);
        $this->sign($this->reviewer);
        $this->review($id, 'approved')->assertConflict();
        $this->assertDatabaseHas('hr_leave_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertSame('finalized', DB::table('payroll_runs')->value('status'));
        $this->review($id, 'rejected')->assertOk();
    }

    private function policy(bool $track, bool $unpaid, ?int $divisor = null): int
    {
        return (int) $this->postJson(self::HR.'/leave-policies', [
            'leave_type_id' => $this->type, 'effective_on' => '2028-04-12',
            'track_balance' => $track, 'is_unpaid' => $unpaid, 'base_divisor' => $divisor,
        ])->assertCreated()->json('data.id');
    }

    private function grant(int $days, int $version)
    {
        return $this->postJson(self::HR.'/leave-grants', [
            'staff_id' => $this->staff, 'leave_type_id' => $this->type, 'year' => 2028, 'total_days' => $days, 'expected_version' => $version,
        ]);
    }

    private function leave(string $start, string $end): array
    {
        return ['staff_id' => $this->staff, 'leave_type_id' => $this->type, 'starts_on' => $start, 'ends_on' => $end,
            'reason' => 'Fictional staff request'];
    }

    private function review(int $id, string $status)
    {
        return $this->postJson(self::HR.'/leave-requests/'.$id.'/review', [
            'status' => $status, 'expected_version' => 1, 'reason' => 'Fictional independent review',
        ]);
    }

    private function actor(string $name, string $role): User
    {
        $person = $this->school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@hr-leave.example.test',
            'password' => 'Fictional phase nine passphrase for tests.', 'is_active' => true])->refresh();
        $person->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $person;
    }

    private function sign(User $user): void
    {
        $user->refresh();
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }
}
