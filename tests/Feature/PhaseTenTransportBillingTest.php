<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTenTransportBillingTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private const TR = self::API.'/transport';

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->travelTo(now()->setDate(2028, 8, 1)->setTime(11, 0));
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->user('operations-admin', Role::ADMINISTRATOR);
        $this->sign($this->admin);
    }

    public function test_opt_in_replaces_the_mapped_line_once_and_reconciles_at_cutoff(): void
    {
        [$year, $class, $section] = $this->academic();
        [$rider, $enrollment] = $this->enroll('Fictional rider', $year, $class, $section);
        [$walker] = $this->enroll('Fictional walker', $year, $class, $section);
        [$route, $first, $last] = $this->route('BILL');
        [$vehicle, $driver] = $this->resources('BILL');
        $run = $this->make(self::TR.'/runs', $this->spec($route, $vehicle, $driver));
        $allocation = $this->make(self::TR.'/allocations', $this->seat($run, $enrollment, $first, $last));
        $tuition = $this->make(self::API.'/fee-heads', ['code' => 'FICT-TUITION', 'name' => 'Fictional tuition']);
        $transport = $this->make(self::API.'/fee-heads', ['code' => 'FICT-TRANSIT', 'name' => 'Fictional transport']);
        $this->make(self::API.'/fee-structures', ['year_id' => $year, 'year_class_id' => $class, 'name' => 'Fictional base plan',
            'starts_on' => '2028-08-01', 'late_fee_paisa' => 0, 'items' => [['fee_head_id' => $tuition, 'amount_paisa' => 300000],
                ['fee_head_id' => $transport, 'amount_paisa' => 100000]]]);
        $this->travelTo(now()->setDate(2028, 8, 12)->setTime(11, 0));
        $p = ['year_id' => $year, 'month' => '2028-08', 'cutoff_on' => '2028-08-12', 'due_on' => '2028-08-16'];
        $opt = $p + ['transport_fee_head_id' => $transport];
        $url = self::API.'/fee-invoices/generate';

        $limited = $this->user('unconfirmed-transport-biller', 'accountant');
        $limited->roles()->firstOrFail()->permissions()->syncWithoutDetaching(DB::table('permissions')
            ->whereIn('name', ['fees.view', 'fees.generate'])->pluck('id'));
        $this->sign($limited);
        $this->postJson($url, $opt + ['mode' => 'preview'])->assertForbidden();

        $this->sign($this->admin);
        $plain = $this->postJson($url, $p + ['mode' => 'preview'])->assertOk()->assertJsonPath('data.total_paisa', 800000)
            ->assertJsonMissingPath('data.transport')->json('data.preview_token');
        $token = $this->postJson($url, $opt + ['mode' => 'preview'])->assertOk()
            ->assertJsonPath('data.total_paisa', 675050)->assertJsonPath('data.transport.charged_invoice_count', 1)
            ->assertJsonPath('data.transport.total_paisa', 75050)->json('data.preview_token');
        $this->postJson($url, $opt + ['mode' => 'issue', 'preview_token' => $plain])->assertConflict();
        $this->postJson(self::TR.'/allocations/'.$allocation.'/end',
            ['ends_on' => '2028-08-12', 'expected_version' => 1, 'reason' => 'Fictional cancellation'])->assertOk();
        $this->postJson($url, $opt + ['mode' => 'issue', 'preview_token' => $token])->assertConflict();
        $this->assertDatabaseCount('fee_periods', 0);
        $this->assertDatabaseCount('fee_invoices', 0);
        $this->make(self::TR.'/allocations', $this->seat($run, $enrollment, $first, $last, '2028-08-12'));
        $fresh = $this->postJson($url, $opt + ['mode' => 'preview'])->assertOk()->json('data.preview_token');
        $posted = $this->postJson($url, $opt + ['mode' => 'issue', 'preview_token' => $fresh])->assertCreated()
            ->assertJsonPath('data.transport.total_paisa', 75050)->json('data');
        $this->postJson($url, $opt + ['mode' => 'issue'])->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.invoice_ids', $posted['invoice_ids']);
        $this->postJson($url, $p + ['mode' => 'issue'])->assertConflict();
        $this->assertDatabaseHas('fee_periods', ['id' => $posted['period_id'], 'transport_fee_head_id' => $transport]);
        $this->assertDatabaseHas('fee_invoices', ['student_id' => $rider, 'issued_paisa' => 375050]);
        $this->assertDatabaseHas('fee_invoices', ['student_id' => $walker, 'issued_paisa' => 300000]);
        $this->assertSame(1, DB::table('fee_invoice_items')->where('fee_head_id', $transport)->count());
        $this->assertDatabaseHas('fee_invoice_items', ['fee_head_id' => $transport, 'amount_paisa' => 75050]);
        $this->getJson(self::TR.'/reconciliation?period_id='.$posted['period_id'].'&fee_head_id='.$transport)->assertOk()
            ->assertJsonPath('data.0.status', 'matched')->assertJsonCount(1, 'data')->assertJsonPath('summary.difference_paisa', 0);
        $this->assertDatabaseCount('fee_payments', 0);
    }

    private function academic(): array
    {
        $year = $this->make(self::API.'/academics/years', ['code' => 'TR28', 'name' => 'Fictional transport year',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01']);
        $base = $this->make(self::API.'/academics/classes', ['name' => 'Fictional grade', 'code' => 'G1']);
        $class = $this->make(self::API.'/academics/year-classes', ['year_id' => $year, 'class_id' => $base]);
        $section = $this->make(self::API.'/academics/sections', ['year_id' => $year, 'year_class_id' => $class, 'code' => 'A', 'name' => 'Fictional class']);
        $this->make(self::API.'/academics/terms', ['year_id' => $year, 'code' => 'T1', 'name' => 'Fictional term',
            'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01']);
        $this->postJson(self::API."/academics/years/{$year}/activate", ['expected_current_year_id' => null])->assertOk();

        return [$year, $class, $section];
    }

    private function enroll(string $name, int $year, int $class, int $section): array
    {
        $student = $this->make(self::API.'/students', ['name' => $name, 'date_of_birth' => '2018-01-02']);
        $this->postJson(self::API."/students/{$student}/enrollments", ['year_id' => $year, 'year_class_id' => $class,
            'section_id' => $section, 'starts_on' => '2028-08-01'])->assertCreated();

        return [$student, (int) DB::table('enrollments')->where('student_id', $student)->value('id')];
    }

    private function route(string $tag): array
    {
        $id = $this->make(self::TR.'/routes', ['code' => $tag, 'name' => 'Fictional route '.$tag, 'direction' => 'inbound', 'is_active' => true]);
        $start = $this->make(self::TR.'/stops', ['route_id' => $id, 'code' => 'A', 'name' => 'Fictional library', 'position' => 1]);
        $end = $this->make(self::TR.'/stops', ['route_id' => $id, 'code' => 'B', 'name' => 'Fictional school', 'position' => 2]);

        return [$id, $start, $end];
    }

    private function resources(string $tag): array
    {
        return [
            $this->make(self::TR.'/vehicles', ['registration_no' => 'TR-'.$tag, 'name' => 'Fictional vehicle '.$tag,
                'seats' => 1, 'safety_valid_until' => '2028-08-31', 'is_active' => true]),
            $this->make(self::TR.'/drivers', ['code' => 'TR-'.$tag, 'name' => 'Fictional driver '.$tag,
                'license_valid_until' => '2028-08-31', 'staff_id' => null, 'is_active' => true]),
        ];
    }

    private function spec(int $route, int $vehicle, int $driver): array
    {
        return ['route_id' => $route, 'vehicle_id' => $vehicle, 'driver_id' => $driver, 'code' => 'AM',
            'starts_on' => '2028-08-01', 'ends_on' => '2028-09-01', 'starts_at' => '07:30', 'ends_at' => '08:00',
            'monthly_fee_paisa' => 75050];
    }

    private function seat(int $run, int $enrollment, int $first, int $last, string $from = '2028-08-01'): array
    {
        return ['run_id' => $run, 'enrollment_id' => $enrollment, 'pickup_stop_id' => $first, 'dropoff_stop_id' => $last,
            'starts_on' => $from, 'ends_on' => '2028-09-01'];
    }

    private function make(string $path, array $body): int
    {
        return (int) $this->postJson($path, $body)->assertCreated()->json('data.id');
    }

    private function user(string $key, string $role): User
    {
        $user = $this->school->users()->create(['name' => 'Fictional '.$key, 'email' => $key.'@transport.example.test',
            'password' => 'Fixture passphrase synthetic only!', 'is_active' => true]);
        $user->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $user->refresh();
    }

    private function sign(User $actor): void
    {
        $this->flushSession();
        $actor->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }
}
