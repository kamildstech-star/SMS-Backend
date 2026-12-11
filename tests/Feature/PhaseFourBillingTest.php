<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PhaseFourBillingTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1';

    private School $school;

    private User $admin;

    private int $year;

    private int $offeringA;

    private int $offeringB;

    private int $sectionA;

    private int $sectionB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->travelTo(now()->setDate(2028, 10, 10)->setTime(12, 0));
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->user($this->school, 'fee-fixture-admin@example.test');
        $this->admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $this->signIn($this->admin);
        $this->year = $this->postJson(self::ROOT.'/academics/years', [
            'code' => 'FEE28', 'name' => 'Fictional billing year', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01',
        ])->assertCreated()->json('data.id');
        [$this->offeringA, $this->sectionA] = $this->classSection('A');
        [$this->offeringB, $this->sectionB] = $this->classSection('B');
    }

    public function test_cutoff_snapshots_override_concession_and_transfer_without_rewriting_an_issued_month(): void
    {
        $head = $this->feeHead();
        $firstPlan = $this->plan($head, $this->offeringA, 300000)->assertCreated()->json('data.id');
        $this->plan($head, $this->offeringA, 350000, '2028-08-21')->assertCreated();
        $secondClass = $this->plan($head, $this->offeringB, 340000)->assertCreated()->json('data.id');
        [$student, $enrollment, $placement] = $this->student('Fixture transferring student');
        $this->student('Fixture after cutoff', '2028-11-01');
        $this->postJson(self::ROOT.'/fee-assignments', [
            'enrollment_id' => $enrollment, 'fee_structure_id' => $secondClass, 'starts_on' => '2028-09-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('fee_structure_id');
        $this->postJson(self::ROOT.'/fee-assignments', [
            'enrollment_id' => $enrollment, 'fee_structure_id' => $firstPlan, 'starts_on' => '2028-09-01',
        ])->assertCreated()->assertJsonPath('data.fee_structure_id', $firstPlan);
        $dir = ['enrollment_id' => $enrollment, 'amount_paisa' => 25000, 'starts_on' => '2028-09-01', 'ends_on' => '2028-10-01', 'reason' => 'Fictional support'];
        $this->postJson(self::ROOT.'/fee-concessions', $dir)->assertCreated();
        $this->postJson(self::ROOT.'/fee-concessions', $dir)->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->getJson(self::ROOT."/fee-assignments?enrollment_id={$enrollment}")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::ROOT."/fee-concessions?enrollment_id={$enrollment}")->assertOk()->assertJsonPath('data.0.amount_paisa', 25000);
        $this->postJson(self::ROOT."/students/{$student}/transfers", [
            'enrollment_id' => $enrollment, 'from_placement_id' => $placement, 'year_class_id' => $this->offeringB,
            'section_id' => $this->sectionB, 'starts_on' => '2028-09-15', 'reason' => 'Fictional transfer',
        ])->assertOk();

        $september = $this->period('2028-09');
        $quote = $this->generate($september)->assertOk()->assertJsonPath('data.eligible_count', 1)->assertJsonPath('data.total_paisa', 275000);
        $id = $this->generate($september, 'issue', $quote->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');
        $path = self::ROOT."/fee-invoices/{$id}";
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_class_id', $this->offeringA)
            ->assertJsonPath('data.fee_structure_id', $firstPlan)->assertJsonPath('data.invoice_no', 'FEE-000001')
            ->assertJsonPath('data.base_paisa', 300000)->assertJsonPath('data.discount_paisa', 25000)
            ->assertJsonPath('data.items.0.amount_paisa', 300000)->assertJsonPath('data.items.1.amount_paisa', -25000)
            ->assertJsonPath('data.balance_paisa', 275000)->assertJsonPath('data.currency', 'PKR');
        $this->generate($september, 'issue')->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.total_paisa', 275000)->assertJsonPath('data.invoice_ids', [$id]);
        $this->generate(array_replace($september, ['due_on' => '2028-09-08']), 'issue')->assertConflict()
            ->assertJsonPath('message', 'This month was already issued with a different cutoff or due date.');

        $october = $this->period('2028-10');
        $nextQuote = $this->generate($october)->assertOk()->assertJsonPath('data.total_paisa', 340000);
        $secondInvoice = $this->generate($october, 'issue', $nextQuote->json('data.preview_token'))
            ->assertCreated()->json('data.invoice_ids.0');
        $this->getJson(self::ROOT."/fee-invoices/{$secondInvoice}")->assertOk()
            ->assertJsonPath('data.year_class_id', $this->offeringB)->assertJsonPath('data.discount_paisa', 0)
            ->assertJsonPath('data.fee_structure_id', $secondClass)->assertJsonPath('data.invoice_no', 'FEE-000002');
        $this->getJson(self::ROOT."/fee-invoices?student_id={$student}&month=2028-09&balance_status=outstanding")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseCount('fee_periods', 2);
        $this->assertDatabaseCount('fee_invoices', 2);
    }

    public function test_missing_and_stale_quotes_do_not_consume_numbers_and_late_fee_posts_only_once(): void
    {
        $head = $this->feeHead();
        $this->student('Fixture billed student');
        $period = $this->period('2028-10');
        $this->generate($period)->assertOk()->assertJsonPath('data.missing_plan_count', 1)
            ->assertJsonPath('data.missing_offering_ids', [$this->offeringA])->assertJsonPath('data.preview_token', null);
        $this->generate($period, 'issue')->assertUnprocessable()->assertJsonValidationErrors('year_id');
        $this->plan($head, $this->offeringA, 300000)->assertCreated();
        $this->generate($period, 'issue')->assertUnprocessable()->assertJsonValidationErrors('preview_token');
        $preview = $this->generate($period)->assertOk()->assertJsonPath('data.total_paisa', 300000);
        $this->plan($head, $this->offeringA, 308500, '2028-09-21', late: 15000)->assertCreated();
        $this->generate($period, 'issue', $preview->json('data.preview_token'))->assertConflict();
        $this->assertDatabaseCount('fee_periods', 0);
        $this->assertDatabaseCount('fee_invoices', 0);
        $this->assertDatabaseMissing('school_sequences', ['sequence_type' => 'fee_invoice']);

        $new = $this->generate($period)->assertOk()->assertJsonPath('data.total_paisa', 308500);
        $id = $this->generate($period, 'issue', $new->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');
        $this->travelTo(now()->setDate(2028, 10, 7)->setTime(12, 0));
        $this->postJson(self::ROOT."/fee-invoices/{$id}/late-fee")->assertConflict();
        $this->travelTo(now()->setDate(2028, 10, 8)->setTime(12, 0));
        $this->postJson(self::ROOT."/fee-invoices/{$id}/late-fee")->assertOk()->assertJsonPath('data.issued_paisa', 308500)
            ->assertJsonPath('data.adjustments_paisa', 15000)->assertJsonPath('data.balance_paisa', 323500)->assertJsonPath('data.late_applied', true);
        $this->postJson(self::ROOT."/fee-invoices/{$id}/late-fee")->assertOk()->assertJsonPath('data.balance_paisa', 323500);
        $this->assertDatabaseCount('fee_adjustments', 1);
        $this->assertDatabaseHas('fee_adjustments', ['invoice_id' => $id, 'kind' => 'late', 'amount_paisa' => 15000]);
        $this->assertDatabaseHas('fee_invoices', ['invoice_no' => 'FEE-000001', 'issued_paisa' => 308500]);
        $this->assertDatabaseCount('fee_invoice_items', 1);

        // A stale flag alone must not allow a second source adjustment.
        DB::table('fee_invoices')->where('id', $id)->update(['late_applied' => false]);
        $this->postJson(self::ROOT."/fee-invoices/{$id}/late-fee")->assertConflict();
        $this->assertDatabaseCount('fee_adjustments', 1);
    }

    public function test_finance_grants_and_school_scope_and_cutoff_are_enforced_on_billing_routes(): void
    {
        $head = $this->feeHead();
        $this->postJson(self::ROOT.'/fee-heads', ['code' => 'tuition', 'name' => 'Duplicate'])->assertUnprocessable()
            ->assertJsonValidationErrors('code');
        $this->plan($head, $this->offeringA, 300000)->assertCreated();
        $this->student('Fixture paying student');
        $future = $this->period('2028-11');
        $this->generate($future)->assertUnprocessable()->assertJsonValidationErrors('cutoff_on');
        $this->generate(array_replace($future, ['cutoff_on' => '2028-10-01']))->assertUnprocessable()->assertJsonValidationErrors('cutoff_on');
        $period = $this->period('2028-10');
        $quote = $this->generate($period)->assertOk();
        $id = $this->generate($period, 'issue', $quote->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');

        $noFees = $this->user($this->school, 'school-only-fixture@example.test');
        $this->signIn($noFees);
        $this->getJson(self::ROOT.'/fee-invoices')->assertForbidden();
        $this->generate($period)->assertForbidden();
        $other = School::query()->create(['code' => 'fixture-fees-other', 'name' => 'Fictional neighboring school']);
        $viewer = $this->user($other, 'neighbor-billing-viewer@example.test');
        $role = $other->roles()->create(['name' => 'Finance viewer fixture', 'slug' => 'fixture-viewer', 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->where('name', 'fees.view')->value('id'));
        $viewer->roles()->attach($role->id);
        // App login only accepts the configured primary school. Represent another school's
        // scoped session directly here to ensure finance reads cannot escape that boundary.
        $this->postJson('/logout')->assertNoContent();
        $this->withSession([Sessions::EPOCH_KEY => $viewer->session_epoch])->actingAs($viewer->refresh(), 'web');
        $this->getJson(self::ROOT.'/fee-invoices')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::ROOT."/fee-invoices/{$id}")->assertNotFound();
        $this->generate($period)->assertForbidden();
    }

    public function test_scholarship_is_a_fixed_nonstacking_directive_with_an_immutable_invoice_label(): void
    {
        $head = $this->feeHead();
        $this->plan($head, $this->offeringA, 100001)->assertCreated();
        [$student, $enrollment] = $this->student('Fictional award recipient');
        $award = ['enrollment_id' => $enrollment, 'amount_paisa' => 25007, 'starts_on' => '2028-09-01', 'reason' => 'Fictional fixed award'];
        $this->postJson(self::ROOT.'/fee-concessions', $award + ['kind' => 'unknown'])->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
        $this->postJson(self::ROOT.'/fee-concessions', $award + ['kind' => 'scholarship'])->assertCreated()
            ->assertJsonPath('data.kind', 'scholarship');
        $this->getJson(self::ROOT."/fee-concessions?enrollment_id={$enrollment}")->assertOk()
            ->assertJsonPath('data.0.kind', 'scholarship')->assertJsonPath('data.0.amount_paisa', 25007);

        $september = $this->period('2028-09');
        $preview = $this->generate($september)->assertOk()->assertJsonPath('data.total_paisa', 74994);
        $id = $this->generate($september, 'issue', $preview->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');

        $this->postJson(self::ROOT.'/fee-concessions', array_replace($award, ['amount_paisa' => 30009, 'starts_on' => '2028-10-01']))
            ->assertCreated()->assertJsonPath('data.kind', 'concession');
        $october = $this->period('2028-10');
        $next = $this->generate($october)->assertOk()->assertJsonPath('data.total_paisa', 69992);
        $id2 = $this->generate($october, 'issue', $next->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');
        $this->getJson(self::ROOT."/fee-invoices/{$id2}")->assertOk()->assertJsonPath('data.student_id', $student)
            ->assertJsonPath('data.discount_paisa', 30009)->assertJsonPath('data.items.1.label', 'Fee concession');
        $this->getJson(self::ROOT."/fee-invoices/{$id}")->assertOk()->assertJsonPath('data.discount_paisa', 25007)
            ->assertJsonPath('data.items.1.label', 'Fee scholarship')->assertJsonPath('data.items.1.amount_paisa', -25007)
            ->assertJsonPath('data.balance_paisa', 74994);
    }

    public function test_billing_writes_require_json_integer_paisa_and_bound_amounts_without_rounding(): void
    {
        $head = $this->feeHead();
        $plan = ['year_id' => $this->year, 'year_class_id' => $this->offeringA, 'name' => 'Synthetic exact minor units',
            'starts_on' => '2028-08-01'];
        foreach ([true, '42', 3.5] as $value) {
            $this->postJson(self::ROOT.'/fee-structures', $plan + ['items' => [['fee_head_id' => $head, 'amount_paisa' => $value]]])
                ->assertUnprocessable()->assertJsonValidationErrors('items.0.amount_paisa');
        }
        $this->postJson(self::ROOT.'/fee-structures', $plan + [
            'items' => [['fee_head_id' => $head, 'amount_paisa' => 9_000_000_000]], 'late_fee_paisa' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->postJson(self::ROOT.'/fee-structures', $plan + [
            'items' => [['fee_head_id' => $head, 'amount_paisa' => 9_000_000_000]], 'late_fee_paisa' => 0,
        ])->assertCreated()->assertJsonPath('data.items.0.amount_paisa', 9_000_000_000);
        $this->assertDatabaseCount('fee_structures', 1);
    }

    public function test_late_fee_does_not_post_when_invoice_projections_disagree_with_the_ledger(): void
    {
        $head = $this->feeHead();
        $this->plan($head, $this->offeringA, 300001, late: 10001)->assertCreated();
        $this->student('Fictional projection fixture');
        $period = $this->period('2028-10');
        $preview = $this->generate($period)->assertOk();
        $id = $this->generate($period, 'issue', $preview->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');

        // Only corrupt this synthetic fixture. The header still adds up, but the
        // supposed 5-paisa adjustment does not exist in the immutable ledger.
        DB::table('fee_invoices')->where('id', $id)->update(['adjustments_paisa' => 5, 'balance_paisa' => 300006]);
        $this->postJson(self::ROOT."/fee-invoices/{$id}/late-fee")->assertConflict();
        $this->assertDatabaseCount('fee_adjustments', 0);
        $this->assertDatabaseHas('fee_invoices', ['id' => $id, 'late_applied' => false, 'balance_paisa' => 300006]);
    }

    public function test_same_student_cannot_be_billed_twice_for_one_calendar_month_after_year_rollover(): void
    {
        // School years can meet halfway through a calendar month.
        $this->patchJson(self::ROOT."/academics/years/{$this->year}", ['ends_on' => '2028-10-05'])->assertOk();
        $head = $this->feeHead();
        $this->plan($head, $this->offeringA, 300000)->assertCreated();
        [$student] = $this->student('Fictional year-rollover student');
        $firstPeriod = $this->period('2028-10');
        $firstQuote = $this->generate($firstPeriod)->assertOk()->assertJsonPath('data.total_paisa', 300000);
        $firstId = $this->generate($firstPeriod, 'issue', $firstQuote->json('data.preview_token'))->assertCreated()->json('data.invoice_ids.0');

        $this->year = $this->postJson(self::ROOT.'/academics/years', [
            'code' => 'MID', 'name' => 'Fictional next year', 'starts_on' => '2028-10-05', 'ends_on' => '2029-08-01',
        ])->assertCreated()->json('data.id');
        [$this->offeringA, $this->sectionA] = $this->classSection('R');
        $this->plan($head, $this->offeringA, 400000, '2028-10-05')->assertCreated();
        $enrollments = $this->postJson(self::ROOT."/students/{$student}/enrollments", [
            'year_id' => $this->year, 'year_class_id' => $this->offeringA, 'section_id' => $this->sectionA, 'starts_on' => '2028-10-05',
        ])->assertCreated()->json('data.enrollments');
        $enrollment = collect($enrollments)->firstWhere('year_id', $this->year)['id'];
        $secondPeriod = array_replace($this->period('2028-10'), ['cutoff_on' => '2028-10-06']);
        $this->generate($secondPeriod)->assertConflict()
            ->assertJsonPath('message', 'One or more selected students already have a fee invoice for this calendar month. Review the existing invoices across academic years before issuing.');
        $this->generate($secondPeriod, 'issue')->assertConflict();
        $this->assertDatabaseCount('fee_periods', 1);
        $this->assertDatabaseCount('fee_invoices', 1);
        $this->generate($firstPeriod, 'issue')->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.invoice_ids', [$firstId])->assertJsonPath('data.total_paisa', 300000);

        $first = (array) DB::table('fee_invoices')->where('id', $firstId)->first();
        unset($first['id']);
        try {
            DB::transaction(function () use ($first, $enrollment, $secondPeriod): void {
                // The second enrollment, class, section and period are all valid.
                // Only the independent student/month DB constraint rejects this fixture.
                $period = DB::table('fee_periods')->insertGetId($secondPeriod + ['school_id' => $this->school->id, 'created_by' => $this->admin->id]);
                DB::table('fee_invoices')->insert(array_replace($first, [
                    'year_id' => $this->year, 'year_class_id' => $this->offeringA, 'section_id' => $this->sectionA,
                    'enrollment_id' => $enrollment, 'period_id' => $period, 'fee_structure_id' => null,
                    'invoice_no' => 'FEE-LOCK-TEST', 'cutoff_on' => $secondPeriod['cutoff_on'],
                ]));
            });
            $this->fail('The database accepted a duplicate monthly invoice.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0]);
            $this->assertMatchesRegularExpression('/fee_invoice_student_month_once|fee_invoices\.school_id, fee_invoices\.student_id, fee_invoices\.month/', $exception->getMessage());
        }
        $this->assertDatabaseCount('fee_periods', 1);
        $this->assertDatabaseCount('fee_invoices', 1);
        $this->assertDatabaseHas('fee_invoices', ['id' => $firstId, 'student_id' => $student, 'month' => '2028-10', 'issued_paisa' => 300000]);
    }

    private function feeHead(): int
    {
        return $this->postJson(self::ROOT.'/fee-heads', ['code' => 'tuition', 'name' => 'Fictional tuition'])
            ->assertCreated()->assertJsonPath('data.code', 'TUITION')->json('data.id');
    }

    private function classSection(string $name): array
    {
        $class = $this->postJson(self::ROOT.'/academics/classes', [
            'code' => 'FIXTURE-'.$name, 'name' => "Fixture class {$name}",
        ])->assertCreated()->json('data.id');
        $offering = $this->postJson(self::ROOT.'/academics/year-classes', [
            'year_id' => $this->year, 'class_id' => $class,
        ])->assertCreated()->json('data.id');
        $section = $this->postJson(self::ROOT.'/academics/sections', [
            'year_id' => $this->year, 'year_class_id' => $offering, 'code' => $name, 'name' => "Fixture section {$name}",
        ])->assertCreated()->json('data.id');

        return [$offering, $section];
    }

    private function student(string $name, string $starts = '2028-08-05'): array
    {
        $id = $this->postJson(self::ROOT.'/students', [
            'name' => $name, 'date_of_birth' => '2016-02-15',
        ])->assertCreated()->json('data.id');
        $data = $this->postJson(self::ROOT."/students/{$id}/enrollments", [
            'year_id' => $this->year, 'year_class_id' => $this->offeringA, 'section_id' => $this->sectionA, 'starts_on' => $starts,
        ])->assertCreated()->json('data.enrollments.0');

        return [$id, $data['id'], $data['placements'][0]['id']];
    }

    private function plan(int $head, int $offering, int $price, string $starts = '2028-08-01', int $late = 0): TestResponse
    {
        return $this->postJson(self::ROOT.'/fee-structures', [
            'year_id' => $this->year, 'year_class_id' => $offering, 'name' => 'Fixture fee plan',
            'starts_on' => $starts, 'late_fee_paisa' => $late,
            'items' => [['fee_head_id' => $head, 'amount_paisa' => $price]],
        ]);
    }

    private function period(string $month): array
    {
        return ['year_id' => $this->year, 'month' => $month, 'cutoff_on' => $month.'-01', 'due_on' => $month.'-07'];
    }

    private function generate(array $period, string $mode = 'preview', ?string $token = null): TestResponse
    {
        return $this->postJson(self::ROOT.'/fee-invoices/generate', $period + [
            'mode' => $mode, 'preview_token' => $token,
        ]);
    }

    private function user(School $school, string $email): User
    {
        return $school->users()->create([
            'name' => 'Synthetic finance fixture', 'email' => $email, 'password' => 'Fictional fees fixture 2028!',
            'is_active' => true,
        ])->refresh();
    }

    private function signIn(User $user): void
    {
        $this->postJson('/logout')->assertNoContent();
        $this->postJson('/login', ['email' => $user->email, 'password' => 'Fictional fees fixture 2028!'])->assertNoContent();
    }
}
