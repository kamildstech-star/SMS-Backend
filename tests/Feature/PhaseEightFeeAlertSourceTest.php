<?php

namespace Tests\Feature;

use App\Domain\Portal\PortalFeeAlertSource;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseEightFeeAlertSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_fee_candidates_use_local_due_date_a_bounded_catch_up_and_a_rollout_floor(): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-10-10T20:00:00Z'));
        $pk = $this->school('KHI', 'Asia/Karachi');
        $us = $this->school('OSL', 'America/Los_Angeles');
        // Karachi is already on the 11th; Los Angeles is still on the 10th.
        $localDue = $this->invoice($pk, '2028-10-11', balance: 50_000);
        $localOlder = $this->invoice($pk, '2028-10-07');
        $old = $this->invoice($pk, '2028-10-03');
        $this->invoice($pk, '2028-10-12');
        $this->invoice($pk, '2028-10-11', balance: 0);
        $this->invoice($us, '2028-10-11');
        $usDue = $this->invoice($us, '2028-10-10');
        $cutoff = '2028-10-08 11:00:00';

        $events = iterator_to_array(PortalFeeAlertSource::candidates($cutoff));
        $this->assertSame([$localDue['subject_id'], $usDue['subject_id']], array_column($events, 'subject_id'));
        $this->assertSame([$localDue], iterator_to_array(PortalFeeAlertSource::candidates($cutoff, 1)));
        $this->assertSame([], iterator_to_array(PortalFeeAlertSource::candidates('2028-10-12 00:00:00')));
        $this->assertSame([$localOlder['subject_id'], $localDue['subject_id'], $usDue['subject_id']],
            array_column(iterator_to_array(PortalFeeAlertSource::candidates('2028-10-01 00:00:00')), 'subject_id'));
        $this->assertFalse(PortalFeeAlertSource::visible((object) $old));

        DB::table('portal_notification_events')->insert($localDue + [
            'heading_template' => 'A fictional fee reminder', 'body_template' => 'Open Fees to review.',
            'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame([$usDue], iterator_to_array(PortalFeeAlertSource::candidates($cutoff, 1)));
        $this->assertTrue(PortalFeeAlertSource::visible((object) $localDue));
        $this->assertFalse(PortalFeeAlertSource::visible((object) array_replace($localDue, ['school_id' => $us->id])));
        $this->assertFalse(PortalFeeAlertSource::visible((object) array_replace($localDue, ['student_id' => $usDue['student_id']])));

        // Isolate the projection from the payment service (tested in Phase 4).
        DB::table('fee_invoices')->where('school_id', $pk->id)->where('id', $localDue['subject_id'])->update([
            'net_paid_paisa' => 100_000, 'balance_paisa' => 0,
        ]);
        $this->assertFalse(PortalFeeAlertSource::visible((object) $localDue));
        $this->assertDatabaseCount('portal_notification_events', 1);
    }

    private function school(string $code, string $timezone): School
    {
        $school = School::query()->create(['code' => $code, 'name' => 'Fictional '.$code]);
        $school->settings()->create(['timezone' => $timezone, 'currency' => 'PKR']);

        return $school;
    }

    /** @return array{school_id:int,type:string,subject_id:int,student_id:int} */
    private function invoice(School $school, string $due, int $balance = 100_000): array
    {
        $code = strtoupper(Str::random(12));
        $put = fn (string $table, array $fields): int => DB::table($table)->insertGetId([
            'school_id' => $school->id, 'created_at' => now(), 'updated_at' => now(), ...$fields,
        ]);
        $office = $school->users()->create(['name' => 'Fictional registrar', 'email' => $code.'@example.test',
            'password' => Str::random(40), 'is_active' => true]);
        $year = $put('academic_years', ['code' => $code, 'name' => 'Fictional year',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01', 'status' => 'open']);
        $class = $put('classes', ['code' => $code, 'name' => 'Fictional class']);
        $offering = $put('year_classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $put('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Fictional section']);
        $student = $put('students', ['admission_no' => $code, 'name' => 'Fictional learner',
            'date_of_birth' => '2015-02-01', 'identity_fingerprint' => hash('sha256', $code), 'status' => 'active']);
        $enrollment = $put('enrollments', ['student_id' => $student, 'year_id' => $year, 'starts_on' => '2028-08-01', 'status' => 'active']);
        $period = $put('fee_periods', ['year_id' => $year, 'month' => '2028-10',
            'cutoff_on' => '2028-10-01', 'due_on' => $due, 'created_by' => $office->id]);
        $invoice = $put('fee_invoices', ['student_id' => $student, 'year_id' => $year, 'year_class_id' => $offering,
            'section_id' => $section, 'enrollment_id' => $enrollment, 'period_id' => $period, 'created_by' => $office->id,
            'invoice_no' => $code, 'month' => '2028-10', 'cutoff_on' => '2028-10-01', 'due_on' => $due,
            'student_name' => 'Fictional learner', 'class_name' => 'Fictional class', 'section_name' => 'Fictional section',
            'school_name' => $school->name, 'admission_no' => $code, 'currency' => 'PKR',
            'base_paisa' => 100_000, 'issued_paisa' => 100_000, 'net_paid_paisa' => 100_000 - $balance, 'balance_paisa' => $balance,
        ]);

        return ['school_id' => $school->id, 'type' => PortalFeeAlertSource::TYPE, 'subject_id' => $invoice, 'student_id' => $student];
    }
}
