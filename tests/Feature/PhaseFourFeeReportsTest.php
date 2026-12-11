<?php

namespace Tests\Feature;

use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseFourFeeReportsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        // 19:30 UTC on October 7 is already October 8 for the school.
        $this->travelTo(Carbon::parse('2028-10-07 19:30:00', 'UTC'));
    }

    public function test_ledger_and_daily_reports_use_exact_allocation_grain_and_posted_dates(): void
    {
        [$school, $reader] = $this->school('reporting');
        $this->signIn($reader);
        $fixture = $this->fixture($school, $reader);
        $year = $fixture['year'];
        $student = $fixture['student'];

        $this->getJson(self::API."/fees/dashboard?year_id={$year}")
            ->assertOk()->assertJsonPath('data.as_of', '2028-10-08')
            ->assertJsonPath('data.invoice_count', 2)->assertJsonPath('data.overdue_count', 1)
            ->assertJsonPath('data.issued_paisa', 700_000)->assertJsonPath('data.adjustments_paisa', -5_000)
            ->assertJsonPath('data.net_paid_paisa', 265_000)->assertJsonPath('data.balance_paisa', 430_000)
            ->assertJsonPath('data.overdue_paisa', 105_000)
            ->assertJsonPath('data.by_method.0.method', 'bank')
            ->assertJsonPath('data.by_method.0.gross_paisa', 100_000)
            ->assertJsonPath('data.by_method.1.method', 'cash')
            ->assertJsonPath('data.by_method.1.gross_paisa', 200_000)
            ->assertJsonPath('data.by_method.1.net_paisa', 165_000);

        $this->getJson(self::API."/fees/defaulters?year_id={$year}&per_page=1")
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $fixture['sept'])
            ->assertJsonPath('data.0.balance_paisa', 105_000)
            ->assertJsonMissingPath('data.0.contact_phone');
        $this->getJson(self::API."/fees/defaulters?year_id={$year}&month=2028-10")->assertOk()->assertJsonCount(0, 'data');

        $ledger = $this->getJson(self::API."/fees/ledger?student_id={$student}")
            ->assertOk()->assertJsonPath('meta.total', 8)
            ->assertJsonPath('data.issued_paisa', 700_000)
            ->assertJsonPath('data.adjustments_paisa', -5_000)
            ->assertJsonPath('data.net_paid_paisa', 265_000)
            ->assertJsonPath('data.balance_paisa', 430_000)
            ->assertJsonMissingPath('data.student.date_of_birth');
        $entries = $ledger->json('data.entries');
        $this->assertSame(430_000, array_sum(array_column($entries, 'delta_paisa')));
        $this->assertSame(['invoice', 'invoice', 'payment', 'payment', 'payment', 'correction', 'refund', 'adjustment'], array_column($entries, 'kind'));
        $this->assertSame('2028-10-05', $entries[7]['date']);
        $this->assertSame(-110_000, $entries[2]['delta_paisa']);
        $this->assertSame('RCPT-001', $entries[2]['reference']);
        $this->getJson(self::API."/fees/ledger?student_id={$student}&page=2&per_page=3")
            ->assertOk()->assertJsonPath('meta.total', 8)->assertJsonCount(3, 'data.entries')
            ->assertJsonPath('data.entries.2.kind', 'correction');

        $this->getJson(self::API.'/fees/collections?date=2028-10-02')
            ->assertOk()->assertJsonPath('data.gross_paisa', 200_000)
            ->assertJsonPath('data.by_class.0.class_name', 'Grade Five')
            ->assertJsonPath('data.by_class.0.gross_paisa', 110_000)
            ->assertJsonPath('data.by_class.1.class_name', 'Grade Six')
            ->assertJsonPath('data.by_class.1.gross_paisa', 90_000);
        $this->getJson(self::API.'/fees/collections?date=2028-10-04')
            ->assertOk()->assertJsonPath('data.gross_paisa', 0)
            ->assertJsonPath('data.corrected_paisa', 20_000)->assertJsonPath('data.refunded_paisa', 15_000)
            ->assertJsonPath('data.net_paisa', -35_000)
            ->assertJsonPath('data.by_class.0.corrected_paisa', 20_000)
            ->assertJsonPath('data.by_class.1.refunded_paisa', 15_000);
        $this->getJson(self::API.'/fees/collections?from=2028-10-02&to=2028-10-04')
            ->assertOk()->assertJsonPath('data.gross_paisa', 300_000)
            ->assertJsonPath('data.out_paisa', 35_000)->assertJsonPath('data.net_paisa', 265_000)
            ->assertJsonPath('data.by_date.2.date', '2028-10-04')->assertJsonPath('data.by_date.2.net_paisa', -35_000);
        $this->getJson(self::API.'/fees/collections?from=2028-10-02')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::API.'/fees/collections?from=2028-10-02&to=2029-02-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::API.'/fees/collections?date=2028-10-04&from=2028-10-02&to=2028-10-04')
            ->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_print_and_reads_require_finance_permission_and_own_school_and_preserve_escaped_snapshots(): void
    {
        [$school, $reader] = $this->school('report-print');
        [$other, $otherReader] = $this->school('foreign-report');
        $fixture = $this->fixture($school, $reader);
        $foreign = $this->fixture($other, $otherReader);
        $challan = self::API.'/fee-invoices/'.$fixture['sept'].'/challan';
        $receipt = self::API.'/fee-payments/'.$fixture['cash'].'/receipt';
        $this->getJson(self::API.'/fees/dashboard')->assertUnauthorized();
        $this->get($challan)->assertUnauthorized();

        $clerk = $school->users()->create(['name' => 'Fixture Clerk', 'email' => 'fee-clerk@example.test',
            'password' => Str::random(40), 'is_active' => true])->refresh();
        $this->signIn($clerk);
        $this->getJson(self::API.'/fees/dashboard')->assertForbidden();
        $this->get($receipt)->assertForbidden();
        $this->postJson('/logout')->assertNoContent();

        $this->signIn($reader);
        $this->assertTrue($reader->allows('fees.view'));
        $this->assertFalse($reader->allows('students.view'));
        $this->flushHeaders()->withHeader('Referer', 'http://127.0.0.1:5173/fees');
        $this->get(self::API.'/fee-invoices/'.$foreign['sept'].'/challan')->assertNotFound();
        $this->get(self::API.'/fee-payments/'.$foreign['cash'].'/receipt')->assertNotFound();
        $this->getJson(self::API.'/fees/dashboard?year_id='.$foreign['year'])->assertNotFound();
        $this->getJson(self::API.'/fees/ledger?student_id='.$foreign['student'])->assertNotFound();

        $school->update(['name' => 'Renamed school after posting']);
        DB::table('students')->where('id', $fixture['student'])->update(['name' => 'Renamed student after posting']);
        $this->get($challan)->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertSee('Monthly Fee <Tuition>')
            ->assertSee('Fixture Learner <One>')
            ->assertSee('PKR 1,050.00')->assertSee('not a payment receipt')
            ->assertDontSee('Renamed school after posting')->assertDontSee('Renamed student after posting')
            ->assertDontSee('<Tuition>', false);
        $this->get($receipt)->assertOk()
            ->assertSee('RCPT-001')->assertSee('PKR 2,000.00')
            ->assertSee('PKR 150.00')->assertSee('PKR 200.00')->assertSee('PKR 1,650.00')
            ->assertSee('Fixture Learner <One>')
            ->assertDontSee('Renamed student after posting')->assertDontSee('BANK-REDACTED');
    }

    public function test_native_pdfs_require_finance_scope_and_generate_distinct_documents(): void
    {
        [$school, $reader] = $this->school('pdf-report');
        [$other, $otherReader] = $this->school('foreign-pdf-report');
        $fixture = $this->fixture($school, $reader);
        $foreign = $this->fixture($other, $otherReader);
        $invoice = self::API.'/fee-invoices/'.$fixture['oct'].'/pdf';
        $challan = self::API.'/fee-invoices/'.$fixture['oct'].'/challan/pdf';
        $receipt = self::API.'/fee-payments/'.$fixture['cash'].'/receipt/pdf';
        foreach ([$invoice, $challan, $receipt] as $path) {
            $this->get($path)->assertUnauthorized();
        }

        $clerk = $school->users()->create(['name' => 'Fixture teacher', 'email' => 'pdf-teacher@example.test',
            'password' => Str::random(40), 'is_active' => true])->refresh();
        $this->signIn($clerk);
        foreach ([$invoice, $challan, $receipt] as $path) {
            $this->get($path)->assertForbidden();
        }
        $this->postJson('/logout')->assertNoContent();
        $this->signIn($reader);
        $this->flushHeaders()->withHeader('Referer', 'http://127.0.0.1:5173/fees');

        $this->get(self::API.'/fee-invoices/'.$foreign['oct'].'/pdf')->assertNotFound();
        $this->get(self::API.'/fee-invoices/'.$foreign['oct'].'/challan/pdf')->assertNotFound();
        $this->get(self::API.'/fee-payments/'.$foreign['cash'].'/receipt/pdf')->assertNotFound();
        foreach ([
            $invoice => 'invoice-FEE-002.pdf',
            $challan => 'challan-FEE-002.pdf',
            $receipt => 'receipt-RCPT-001.pdf',
        ] as $path => $name) {
            $response = $this->get($path)->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'attachment; filename='.$name)
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringEndsWith('%%EOF', trim($response->getContent()));
        }

        $this->get(self::API.'/fee-invoices/'.$fixture['oct'].'/challan')
            ->assertOk()
            ->assertSeeInOrder(['Balance on this challan', 'PKR 3,250.00', 'Earlier unpaid invoices (1)',
                'PKR 1,050.00', 'Total including earlier unpaid invoices', 'PKR 4,300.00'])
            ->assertSee('not charged again');
        $this->get(self::API.'/fee-payments/'.$fixture['cash'].'/receipt')
            ->assertOk()->assertSeeInOrder(['Correction:', 'FEE-001 (2028-09)', 'PKR 200.00',
                'Refund:', 'FEE-002 (2028-10)', 'PKR 150.00']);
        $this->assertDatabaseHas('fee_invoices', ['id' => $fixture['oct'], 'issued_paisa' => 400_000, 'balance_paisa' => 325_000]);
    }

    public function test_native_a4_invoice_can_exceed_one_page_without_dropping_items(): void
    {
        [$school, $reader] = $this->school('pdf-many-items');
        $fixture = $this->fixture($school, $reader);
        $id = $fixture['oct'];
        DB::table('fee_invoice_items')->where('school_id', $school->id)->where('invoice_id', $id)
            ->update(['amount_paisa' => 371_000]);
        // Use the maximum supported plan items, with wrapping labels to force a second page.
        for ($i = 2; $i <= 30; $i++) {
            DB::table('fee_invoice_items')->insert([
                'school_id' => $school->id, 'invoice_id' => $id, 'position' => $i,
                'label' => "Item {$i}: Supplemental classroom materials with fictional monthly curriculum reference and label",
                'amount_paisa' => 1_000,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->signIn($reader);
        $pdf = $this->get(self::API."/fee-invoices/{$id}/pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->getContent();
        $matches = preg_match_all('/\/Type\s*\/Page\b/', $pdf);
        $this->assertGreaterThanOrEqual(2, $matches);
        $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+595\.[0-9]+\s+841\.[0-9]+\s*\]/', $pdf);
    }

    private function school(string $code): array
    {
        $school = School::query()->create(['code' => $code, 'name' => 'School <Fixture>']);
        $school->settings()->create(['timezone' => 'Asia/Karachi', 'currency' => 'PKR']);
        $reader = $school->users()->create([
            'name' => 'Fixture Reader',
            'email' => $code.'@example.test',
            'password' => Str::random(40),
            'is_active' => true,
        ])->refresh();
        $role = $school->roles()->create(['slug' => 'fee-reader', 'name' => 'Fee reader']);
        $role->permissions()->attach(Permission::query()->where('name', 'fees.view')->value('id'));
        $reader->roles()->attach($role);

        return [$school, $reader];
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user->refresh(), 'web')->withSession([Sessions::EPOCH_KEY => $user->session_epoch]);
    }

    private function fixture(School $school, User $actor): array
    {
        // Seed immutable financial facts directly so assertions isolate report calculations
        // from the separately tested issuing and collection write paths.
        $put = fn (string $table, array $fields) => DB::table($table)->insertGetId([
            'school_id' => $school->id,
            'created_at' => '2028-10-01 07:00:00',
            'updated_at' => '2028-10-01 07:00:00',
            ...$fields,
        ]);
        $year = $put('academic_years', ['code' => 'Y28', 'name' => '2028–29',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01', 'status' => 'open']);
        $student = $put('students', ['admission_no' => 'ADM-001', 'name' => 'Fixture Learner <One>',
            'date_of_birth' => '2015-02-01', 'identity_fingerprint' => str_repeat('a', 64), 'status' => 'withdrawn',
            'contact_phone' => '03000000000']);
        $enrollment = $put('enrollments', ['student_id' => $student, 'year_id' => $year,
            'starts_on' => '2028-08-01', 'ends_on' => '2028-10-06', 'status' => 'withdrawn']);
        $actorId = $actor->id;

        $invoice = function (array $row) use ($put, $school, $actorId, $year, $student, $enrollment): int {
            [$code, $className, $month, $due, $no, $total, $adjustment, $netPaid] = $row;
            $classId = $put('classes', ['code' => $code, 'name' => $className]);
            $offering = $put('year_classes', ['year_id' => $year, 'class_id' => $classId]);
            $section = $put('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Section A']);
            $cutoff = $month.'-01';
            $period = $put('fee_periods', ['year_id' => $year, 'month' => $month,
                'cutoff_on' => $cutoff, 'due_on' => $due, 'created_by' => $actorId]);
            $id = $put('fee_invoices', [
                'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section,
                'enrollment_id' => $enrollment, 'student_id' => $student, 'period_id' => $period,
                'invoice_no' => $no, 'month' => $month, 'cutoff_on' => $cutoff, 'due_on' => $due,
                'student_name' => 'Fixture Learner <One>', 'admission_no' => 'ADM-001', 'class_name' => $className,
                'section_name' => 'Section A', 'school_name' => $school->name, 'created_by' => $actorId,
                'base_paisa' => $total, 'issued_paisa' => $total, 'adjustments_paisa' => $adjustment,
                'net_paid_paisa' => $netPaid, 'balance_paisa' => $total + $adjustment - $netPaid,
                'created_at' => $cutoff.' 07:00:00',
            ]);
            $put('fee_invoice_items', ['invoice_id' => $id, 'label' => 'Monthly Fee <Tuition>',
                'amount_paisa' => $total, 'position' => 1]);

            return $id;
        };
        $sept = $invoice(['C5', 'Grade Five', '2028-09', '2028-09-05', 'FEE-001', 300_000, -5_000, 190_000]);
        $oct = $invoice(['C6', 'Grade Six', '2028-10', '2028-10-08', 'FEE-002', 400_000, 0, 75_000]);
        $put('fee_adjustments', ['invoice_id' => $sept, 'kind' => 'manual', 'amount_paisa' => -5_000,
            'created_by' => $actorId, 'reason' => 'Synthetic test credit', 'created_at' => '2028-10-04 22:15:00']);

        $payment = function (string $method, int $total, string $day, string $receipt) use ($put, $school, $student, $actorId): int {
            $shift = $method === 'cash'
                ? $put('cashier_shifts', ['cashier_id' => $actorId, 'business_date' => $day, 'opening_paisa' => 0, 'status' => 'closed'])
                : null;
            $id = $put('fee_payments', ['student_id' => $student, 'amount_paisa' => $total, 'method' => $method,
                'business_date' => $day, 'shift_id' => $shift, 'created_by' => $actorId,
                'bank_channel' => $method === 'bank' ? 'TEST-BANK' : null, 'bank_reference' => $method === 'bank' ? 'BANK-REDACTED' : null,
                'client_key' => (string) Str::uuid(), 'request_hash' => str_repeat('1', 64), 'created_at' => $day.' 07:00:00']);
            $put('fee_receipts', ['payment_id' => $id, 'receipt_no' => $receipt, 'school_name' => $school->name,
                'student_name' => 'Fixture Learner <One>', 'admission_no' => 'ADM-001']);

            return $id;
        };
        $cash = $payment('cash', 200_000, '2028-10-02', 'RCPT-001');
        $bank = $payment('bank', 100_000, '2028-10-03', 'RCPT-002');
        $allocate = fn (int $paymentId, int $invoiceId, int $amount) => $put('fee_payment_allocations',
            ['payment_id' => $paymentId, 'invoice_id' => $invoiceId, 'student_id' => $student, 'amount_paisa' => $amount]);
        $allocation = $allocate($cash, $sept, 110_000);
        $allocationTwo = $allocate($cash, $oct, 90_000);
        $allocate($bank, $sept, 100_000);

        $refundId = $put('fee_refunds', ['payment_id' => $cash, 'amount_paisa' => 15_000, 'status' => 'settled',
            'reason' => 'Synthetic refund', 'requested_by' => $actorId, 'client_key' => (string) Str::uuid(), 'request_hash' => str_repeat('2', 64)]);
        $outShift = $put('cashier_shifts', ['cashier_id' => $actorId, 'business_date' => '2028-10-04', 'opening_paisa' => 35_000, 'status' => 'closed']);
        foreach ([
            ['correction', 20_000, $allocation, null],
            ['refund', 15_000, $allocationTwo, $refundId],
        ] as [$kind, $amount, $allocatedId, $linkedRefund]) {
            $reversal = $put('fee_reversals', ['payment_id' => $cash, 'refund_id' => $linkedRefund, 'kind' => $kind,
                'amount_paisa' => $amount, 'reason' => 'Synthetic outflow', 'created_by' => $actorId,
                'shift_id' => $outShift, 'business_date' => '2028-10-04', 'client_key' => (string) Str::uuid(),
                'request_hash' => str_repeat('3', 64), 'created_at' => '2028-10-04 07:00:00']);
            $put('fee_allocation_reversals', ['payment_id' => $cash, 'reversal_id' => $reversal,
                'allocation_id' => $allocatedId, 'amount_paisa' => $amount]);
        }

        return compact('year', 'student', 'sept', 'oct', 'cash');
    }
}
