<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Payments\StripeTestFeeSettlement;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PhaseElevenStripeFeeSettlementTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private School $school;

    private User $office;

    private array $invoices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->travelTo(CarbonImmutable::parse('2028-07-20T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
        config(['stripe_sandbox.enabled' => true, 'stripe_sandbox.school_id' => $this->school->id]);
        $this->office = $this->actor('office', Role::ADMINISTRATOR);
        $this->sign($this->office);
    }

    public function test_exact_test_settlement_has_one_simulation_and_never_posts_real_money(): void
    {
        [$first, $second] = $this->fixtures(['first', 'different']);
        $attempt = $this->attempt($first);
        $duplicate = $this->attempt($first);
        $other = $this->attempt($second);
        $canonical = $this->snapshot();
        $result = $this->settle($attempt, 'pi_fixture_1', 75050);
        $this->assertSame('simulated', $result['status']);
        $this->assertSame('stripe_test', $result['method']);
        $this->assertSame(75050, $result['amount_paisa']);
        $this->assertSame('PKR', $result['currency']);
        $this->assertSame(0, $result['simulated_balance_paisa']);
        $this->assertSame('TST-'.strtoupper($attempt->reference), $result['receipt_no']);
        $this->assertSame($result, $this->settle($attempt, 'pi_fixture_1', 75050));
        $this->assertTrue(StripeTestFeeSettlement::hasSimulatedReceipt($this->school->id, $attempt->invoice_id));
        $this->assertNull(StripeTestFeeSettlement::outcomeFor($this->school->id + 1, $attempt->id));
        $this->assertSame($result, StripeTestFeeSettlement::outcomeFor($this->school->id, $attempt->id));
        $exception = $this->settle($duplicate, 'pi_fixture_different_checkout', 75050);
        $this->assertSame('unapplied', $exception['status']);
        $this->assertSame('already_simulated', $exception['reason']);
        $this->assertNull($exception['receipt_no']);
        $this->expectStatus(fn () => $this->settle($other, 'pi_fixture_1', 75050), 409);
        $this->assertSame($canonical, $this->snapshot());
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 2);
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseCount('fee_receipts', 0);
        $this->assertDatabaseCount('cashier_shifts', 0);
    }

    public function test_manual_full_or_partial_payment_keeps_sandbox_capture_unapplied(): void
    {
        [$partial, $full, $revoked, $adjusted] = $this->fixtures(['partial', 'full', 'revoked', 'adjusted']);
        $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 0])->assertCreated();
        foreach ([[$partial, 10000], [$full, 75050]] as [$child, $cash]) {
            $attempt = $this->attempt($child);
            $this->postJson(self::API.'/fee-payments', [
                'method' => 'cash', 'student_id' => $attempt->student_id, 'amount_paisa' => $cash,
                'allocations' => [['invoice_id' => $attempt->invoice_id, 'amount_paisa' => $cash]],
                'client_key' => (string) Str::uuid(),
            ])->assertCreated();
            $snapshot = $this->snapshot();
            $e = $this->settle($attempt, 'pi_fixture_cash_'.$cash, 75050);
            $this->assertSame('unapplied', $e['status']);
            $this->assertSame('invoice_changed', $e['reason']);
            $this->assertNull($e['receipt_no']);
            $this->assertSame($e, $this->settle($attempt, 'pi_fixture_cash_'.$cash, 75050));
            $this->assertSame($snapshot, $this->snapshot());
            $this->assertSame(75050 - $cash, (int) DB::table('fee_invoices')->where('id', $attempt->invoice_id)->value('balance_paisa'));
        }

        $attempt = $this->attempt($revoked);
        $identity = DB::table('portal_identities')->where('user_id', $attempt->user_id)->value('id');
        $this->deleteJson(self::API.'/portal-identities/'.$identity, ['reason' => 'Fictional identity revoked before provider result'])->assertOk();
        $e = $this->settle($attempt, 'pi_fixture_revoked', 75050);
        $this->assertSame('access_changed', $e['reason']);
        $this->assertNull($e['receipt_no']);
        $attempt = $this->attempt($adjusted);
        foreach ([500, -500] as $change) {
            $this->postJson(self::API.'/fee-adjustments', [
                'invoice_id' => $attempt->invoice_id, 'amount_paisa' => $change,
                'reason' => 'Fictional offsetting adjustment inside the same clock second', 'client_key' => (string) Str::uuid(),
            ])->assertCreated();
        }
        $this->assertSame(75050, (int) DB::table('fee_invoices')->where('id', $attempt->invoice_id)->value('balance_paisa'));
        $this->assertSame('invoice_changed', $this->settle($attempt, 'pi_fixture_offset', 75050)['reason']);
        $this->assertDatabaseCount('fee_receipts', 2);
        $this->assertDatabaseCount('fee_payments', 2);
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 4);
    }

    public function test_explicit_test_scope_and_currency_fail_closed(): void
    {
        [$child] = $this->fixtures(['scope']);
        $attempt = $this->attempt($child);
        config(['stripe_sandbox.enabled' => false]);
        $this->expectStatus(fn () => $this->settle($attempt, 'pi_fixture_disabled', 75050), 403);
        config(['stripe_sandbox.enabled' => true, 'stripe_sandbox.school_id' => $this->school->id + 1]);
        $this->expectStatus(fn () => $this->settle($attempt, 'pi_fixture_wrong_school', 75050), 403);
        config(['stripe_sandbox.school_id' => $this->school->id]);
        $this->app->instance('env', 'production');
        try {
            $this->expectStatus(fn () => $this->settle($attempt, 'pi_fixture_prod_disabled', 75050), 403);
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertDatabaseCount('stripe_test_fee_outcomes', 0);
        $e = $this->settle($attempt, 'pi_fixture_wrong_currency', 75050, 'USD');
        $this->assertSame('currency_mismatch', $e['reason']);
        $this->assertNull($e['receipt_no']);

        $other = $this->attempt($child);
        $e = $this->settle($other, 'pi_fixture_wrong_amount', 75049);
        $this->assertSame('amount_mismatch', $e['reason']);
        $this->assertNull($e['receipt_no']);
        $broken = $this->attempt($child);
        // Synthetic storage fault: an invoice total no longer matches its append-only facts.
        DB::table('fee_invoices')->where('id', $broken->invoice_id)->update(['balance_paisa' => 75051]);
        $e = $this->settle($broken, 'pi_fixture_review', 75050);
        $this->assertSame('ledger_requires_review', $e['reason']);
        $this->assertNull($e['receipt_no']);
        $this->assertSame(75051, (int) DB::table('fee_invoices')->where('id', $broken->invoice_id)->value('balance_paisa'));
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseCount('fee_receipts', 0);
    }

    private function fixtures(array $labels): array
    {
        $year = $this->make('/academics/years', ['code' => 'Y27', 'name' => 'Fictional year', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $base = $this->make('/academics/classes', ['name' => 'Fictional grade', 'code' => 'S1']);
        $class = $this->make('/academics/year-classes', ['year_id' => $year, 'class_id' => $base]);
        $section = $this->make('/academics/sections', ['year_id' => $year, 'year_class_id' => $class, 'code' => 'A', 'name' => 'Fictional classroom']);
        $this->make('/academics/terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Fictional term', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->postJson(self::API."/academics/years/{$year}/activate", ['expected_current_year_id' => null])->assertOk();
        $head = $this->make('/fee-heads', ['name' => 'Fictional tuition', 'code' => 'P11']);
        $this->make('/fee-structures', ['year_id' => $year, 'year_class_id' => $class, 'name' => 'Synthetic plan',
            'starts_on' => '2027-08-01', 'late_fee_paisa' => 0, 'items' => [['fee_head_id' => $head, 'amount_paisa' => 75050]]]);
        $children = [];
        foreach ($labels as $label) {
            $student = $this->make('/students', ['name' => 'Fictional pupil '.$label, 'date_of_birth' => '2016-05-01']);
            $this->postJson(self::API."/students/{$student}/enrollments", [
                'year_id' => $year, 'year_class_id' => $class, 'section_id' => $section, 'starts_on' => '2027-08-01',
            ])->assertCreated();
            $user = $this->actor('student-'.$label, 'student');
            $this->make('/portal-identities', ['user_id' => $user->id, 'student_id' => $student, 'reason' => 'Fictional identity verification']);
            $children[] = ['student_id' => $student, 'user_id' => $user->id];
        }
        $period = ['year_id' => $year, 'month' => '2028-07', 'cutoff_on' => '2028-07-01', 'due_on' => '2028-07-25'];
        $url = self::API.'/fee-invoices/generate';
        $token = $this->postJson($url, $period + ['mode' => 'preview'])->assertOk()->json('data.preview_token');
        $this->postJson($url, $period + ['mode' => 'issue', 'preview_token' => $token])->assertCreated();
        $this->invoices = DB::table('fee_invoices')->get()->keyBy('student_id')->all();

        return $children;
    }

    private function attempt(array $child): object
    {
        $invoice = $this->invoices[$child['student_id']];
        $id = DB::table('stripe_test_attempts')->insertGetId($child + [
            'school_id' => $this->school->id, 'invoice_id' => $invoice->id, 'amount_paisa' => $invoice->balance_paisa,
            'currency' => 'PKR', 'reference' => (string) Str::uuid(), 'invoice_fingerprint' => StripeTestFeeSettlement::quoteFingerprint($this->school, $invoice),
            'request_key' => (string) Str::uuid(), 'expires_at' => now()->addHour(), 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('stripe_test_attempts')->where('id', $id)->first();
    }

    private function settle(object $attempt, string $intent, int $amount, string $currency = 'pkr'): array
    {
        return DB::transaction(function () use ($attempt, $intent, $amount, $currency): array {
            $school = School::query()->whereKey($this->school->id)->lockForUpdate()->firstOrFail();

            return StripeTestFeeSettlement::apply($school, $attempt, $intent, $amount, $currency);
        });
    }

    private function snapshot(): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), [
            'fee_invoices', 'fee_payments', 'fee_payment_allocations', 'fee_receipts', 'cashier_shifts',
            'fee_adjustments', 'fee_allocation_reversals',
        ]);
    }

    private function expectStatus(callable $run, int $status): void
    {
        try {
            $run();
            $this->fail('Expected settlement exception.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    private function actor(string $handle, string $role): User
    {
        $u = $this->school->users()->create(['name' => 'Fictional '.$handle, 'email' => $handle.'@stripe-p11.example.test',
            'password' => 'Synthetic checkout fixture only!', 'is_active' => true]);
        $u->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $u->refresh();
    }

    private function sign(User $u): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $u->session_epoch])->actingAs($u, 'web');
    }

    private function make(string $path, array $value): int
    {
        return (int) $this->postJson(self::API.$path, $value)->assertCreated()->json('data.id');
    }
}
