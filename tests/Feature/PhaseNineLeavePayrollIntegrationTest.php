<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseNineLeavePayrollIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_unpaid_leave_invalidates_submitted_payroll_and_is_frozen_only_after_refresh_and_review(): void
    {
        [$maker, $reviewer] = $this->actors();
        $this->sign($maker);
        [$staff, $type] = $this->setupUnpaid(30, 5);
        $draft = $this->postJson('/api/v1/payroll/runs', ['staff_id' => $staff, 'month' => '2028-04'])
            ->assertCreated()->assertJsonPath('data.net_paisa', 5000000)->json('data');
        $path = '/api/v1/payroll/runs/'.$draft['id'];
        $leave = $this->leave($staff, $type, '2028-04-12', '2028-04-14');
        $submitted = $this->postJson($path.'/submit', ['expected_version' => $draft['version']])
            ->assertOk()->assertJsonPath('data.net_paisa', 5000000)->json('data');
        $this->sign($reviewer);
        $this->approve($leave);
        $this->postJson($path.'/finalize', ['expected_version' => $submitted['version']])->assertConflict();
        $returned = $this->postJson($path.'/return', ['expected_version' => $submitted['version'], 'reason' => 'Fictional leave since submission'])
            ->assertOk()->json('data');

        $this->sign($maker);
        $this->postJson($path.'/submit', ['expected_version' => $returned['version']])->assertConflict();
        $refreshed = $this->postJson($path.'/refresh', ['expected_version' => $returned['version']])
            ->assertOk()->assertJsonPath('data.net_paisa', 4500000)->assertJsonPath('data.deductions_paisa', 500000)
            ->assertJsonPath('data.items.0.source_calendar_days', 3)->assertJsonPath('data.items.0.source_request_ids.0', $leave['id'])->json('data');
        $submitted = $this->postJson($path.'/submit', ['expected_version' => $refreshed['version']])->assertOk()->json('data');
        $this->sign($reviewer);
        $this->postJson($path.'/finalize', ['expected_version' => $submitted['version']])
            ->assertOk()->assertJsonPath('data.net_paisa', 4500000);

        $this->sign($maker);
        $later = $this->leave($staff, $type, '2028-04-17', '2028-04-18');
        $this->sign($reviewer);
        $this->postJson('/api/v1/hr/leave-requests/'.$later['id'].'/review', ['expected_version' => $later['version'],
            'status' => 'approved', 'reason' => 'Fictional late payroll review'])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('data.net_paisa', 4500000)
            ->assertJsonCount(1, 'data.items.0.source_request_ids')->assertJsonPath('data.items.0.source_request_ids.0', $leave['id']);
        $this->assertDatabaseCount('payroll_amount_revisions', 2);
    }

    public function test_full_approved_deduction_can_close_at_zero_without_false_payment(): void
    {
        [$maker, $reviewer] = $this->actors();
        $this->sign($maker);
        [$staff, $type] = $this->setupUnpaid(3, 3);
        $leave = $this->leave($staff, $type, '2028-04-12', '2028-04-14');
        $this->sign($reviewer);
        $this->approve($leave);
        $this->sign($maker);
        $draft = $this->postJson('/api/v1/payroll/runs', ['staff_id' => $staff, 'month' => '2028-04'])
            ->assertCreated()->assertJsonPath('data.net_paisa', 0)->json('data');
        $path = '/api/v1/payroll/runs/'.$draft['id'];
        $submitted = $this->postJson($path.'/submit', ['expected_version' => $draft['version']])->assertOk()->json('data');
        $this->sign($reviewer);
        $final = $this->postJson($path.'/finalize', ['expected_version' => $submitted['version']])
            ->assertOk()->assertJsonPath('data.net_paisa', 0)->json('data');
        $this->postJson($path.'/record-payment', ['expected_version' => $final['version'], 'paid_on' => '2028-04-12',
            'reference' => 'P9-ZERO-NO-PAYMENT'])->assertConflict();
        $this->getJson('/api/v1/payroll/report?month=2028-04')->assertOk()->assertJsonPath('data.no_cash_count', 1)
            ->assertJsonPath('data.unpaid_count', 0)->assertJsonPath('data.paid_count', 0)->assertJsonPath('data.outstanding_paisa', 0);
        $this->assertDatabaseCount('payroll_payment_records', 0);
    }

    private function actors(): array
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2028-04-12T08:00:00Z'));
        $school = AccessCatalog::initialize();
        $role = $school->roles()->where('slug', Role::ADMINISTRATOR)->value('id');

        return array_map(function ($name) use ($school, $role): User {
            $actor = $school->users()->create(['name' => 'Fictional payroll '.$name,
                'email' => "$name@phase9c.example.test", 'password' => 'Fictional fixture use only!', 'is_active' => true])->refresh();
            $actor->roles()->attach($role);

            return $actor;
        }, ['maker', 'reviewer']);
    }

    private function setupUnpaid(int $divisor, int $days): array
    {
        $staff = $this->postJson('/api/v1/hr/staff', ['name' => 'Fictional leave staff', 'employee_no' => 'P9C-LEAVE',
            'is_teaching_eligible' => false, 'hired_on' => '2028-01-01'])->assertCreated()->json('data.id');
        $type = $this->postJson('/api/v1/hr/leave-types', ['code' => 'P9CU', 'name' => 'Fictional unpaid leave'])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/hr/leave-policies', ['leave_type_id' => $type, 'effective_on' => '2028-04-12',
            'track_balance' => true, 'is_unpaid' => true, 'base_divisor' => $divisor])->assertCreated();
        $this->postJson('/api/v1/hr/leave-grants', ['staff_id' => $staff, 'leave_type_id' => $type, 'year' => 2028,
            'total_days' => $days, 'expected_version' => 0])->assertCreated();
        $this->postJson('/api/v1/payroll/structures', ['staff_id' => $staff, 'starts_on' => '2028-04-01',
            'base_paisa' => 5000000, 'items' => []])->assertCreated();

        return [$staff, $type];
    }

    private function leave(int $staff, int $type, string $start, string $end): array
    {
        return $this->postJson('/api/v1/hr/leave-requests', ['staff_id' => $staff, 'leave_type_id' => $type,
            'starts_on' => $start, 'ends_on' => $end, 'reason' => 'Fictional approved unpaid leave'])
            ->assertCreated()->json('data');
    }

    private function approve(array $leave): void
    {
        $this->postJson('/api/v1/hr/leave-requests/'.$leave['id'].'/review', ['expected_version' => $leave['version'],
            'status' => 'approved', 'reason' => 'Fictional independent approval'])->assertOk();
    }

    private function sign(User $actor): void
    {
        $actor->refresh();
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }
}
