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

final class PhaseTenTransportTest extends TestCase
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

    public function test_run_conflicts_scope_and_dated_capacity_are_enforced_without_rewriting_history(): void
    {
        [$year, $class, $section] = $this->academic();
        [$studentA, $enrollmentA] = $this->enroll('Fictional passenger A', $year, $class, $section);
        [, $enrollmentB] = $this->enroll('Fictional passenger B', $year, $class, $section);
        [$route, $first, $last] = $this->route('A');
        [$routeB, $otherFirst, $otherLast] = $this->route('B');
        [$vehicle, $driver] = $this->resources('A');
        [$vehicleB, $driverB] = $this->resources('B');
        $spec = $this->spec($route, $vehicle, $driver);
        $run = $this->postJson(self::TR.'/runs', $spec)->assertCreated()->assertJsonPath('data.seat_capacity', 1)->json('data.id');
        $this->postJson(self::TR.'/runs', array_replace($spec, ['code' => 'DUP', 'driver_id' => $driverB]))
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $this->postJson(self::TR.'/runs', array_replace($spec, ['code' => 'DUP', 'vehicle_id' => $vehicleB]))
            ->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        $second = $this->make(self::TR.'/runs', array_replace($spec, ['route_id' => $routeB, 'code' => 'MID',
            'starts_at' => '08:00', 'ends_at' => '08:45']));
        $this->postJson(self::TR.'/stops', ['route_id' => $route, 'code' => 'X', 'name' => 'Late add', 'position' => 3])->assertConflict();

        $seat = $this->seat($run, $enrollmentA, $first, $last);
        $this->postJson(self::TR.'/allocations', array_replace($seat, ['dropoff_stop_id' => $otherLast]))
            ->assertUnprocessable()->assertJsonValidationErrors('dropoff_stop_id');
        $this->postJson(self::TR.'/allocations', array_replace($seat, ['pickup_stop_id' => $last, 'dropoff_stop_id' => $first]))
            ->assertUnprocessable()->assertJsonValidationErrors('dropoff_stop_id');
        $id = $this->postJson(self::TR.'/allocations', $seat)->assertCreated()->assertJsonPath('data.monthly_fee_paisa', 75050)->json('data.id');
        $this->postJson(self::TR.'/allocations', $this->seat($second, $enrollmentA, $otherFirst, $otherLast))
            ->assertConflict();
        $this->postJson(self::TR.'/allocations', $this->seat($run, $enrollmentB, $first, $last))->assertConflict();
        $end = ['ends_on' => '2028-08-03', 'expected_version' => 1, 'reason' => 'Synthetic move to different service'];
        $this->postJson(self::TR."/runs/{$run}/end", $end)->assertConflict();
        $this->postJson(self::TR."/allocations/{$id}/end", $end)->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson(self::TR."/allocations/{$id}/end", $end)->assertConflict();
        $later = $this->make(self::TR.'/allocations', $this->seat($run, $enrollmentB, $first, $last, '2028-08-03'));
        $this->getJson(self::TR.'/allocations?on=2028-08-02')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonCount(1, 'data');
        $this->getJson(self::TR.'/allocations?on=2028-08-03')->assertOk()->assertJsonPath('data.0.id', $later)->assertJsonCount(1, 'data');
        $this->getJson(self::TR.'/enrollments?on=2028-08-03&q=passenger+A')->assertOk()->assertJsonPath('data.0.student_id', $studentA);
        $this->assertDatabaseHas('student_transport_assignments', ['id' => $id, 'starts_on' => '2028-08-01', 'ends_on' => '2028-08-03']);
        $this->assertDatabaseCount('fee_invoices', 0);

        $foreign = School::query()->create(['name' => 'Fictional other school', 'code' => 'TR-OTHER']);
        $foreignVehicle = DB::table('transport_vehicles')->insertGetId(['school_id' => $foreign->id, 'name' => 'Other school van',
            'registration_no' => 'OTHER', 'seats' => 12, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson(self::TR.'/runs', array_replace($spec, ['vehicle_id' => $foreignVehicle]))->assertNotFound();
        $teacher = $this->user('operations-teacher', 'teacher');
        $teacher->roles()->firstOrFail()->permissions()->syncWithoutDetaching(DB::table('permissions')->where('name', 'transport.view')->pluck('id'));
        $this->sign($teacher);
        $this->getJson(self::TR.'/allocations')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson(self::TR.'/allocations', $seat)->assertForbidden();
        $this->getJson(self::TR.'/finance-options/fee-heads')->assertForbidden();
        $this->sign($this->user('operations-parent', 'parent'));
        $this->getJson(self::TR.'/allocations')->assertForbidden();
    }

    public function test_existing_invoice_lines_reconcile_at_the_transfer_cutoff_without_new_charges(): void
    {
        [$year, $class, $section] = $this->academic();
        [$student, $enrollment] = $this->enroll('Fictional Carrier', $year, $class, $section);
        $this->enroll('Fictional Walker', $year, $class, $section);
        [$route, $first, $last] = $this->route('M');
        [$vehicle, $driver] = $this->resources('M');
        $run = $this->make(self::TR.'/runs', $this->spec($route, $vehicle, $driver));
        $this->make(self::TR.'/allocations', $this->seat($run, $enrollment, $first, $last));
        $this->travelTo(now()->setDate(2028, 8, 12)->setTime(11, 0));
        $transportHead = $this->make(self::API.'/fee-heads', ['code' => 'FICT-TRANSPORT', 'name' => 'Fictional transport']);
        $tuition = $this->make(self::API.'/fee-heads', ['code' => 'FICT-TUITION', 'name' => 'Fictional tuition']);
        $this->make(self::API.'/fee-structures', ['year_id' => $year, 'year_class_id' => $class, 'name' => 'Fictional plan',
            'starts_on' => '2028-08-01', 'late_fee_paisa' => 0, 'items' => [['fee_head_id' => $tuition, 'amount_paisa' => 300000],
                ['fee_head_id' => $transportHead, 'amount_paisa' => 75050]]]);
        $p = ['year_id' => $year, 'month' => '2028-08', 'cutoff_on' => '2028-08-10', 'due_on' => '2028-08-16'];
        $url = self::API.'/fee-invoices/generate';
        $token = $this->postJson($url, $p + ['mode' => 'preview'])->assertOk()->json('data.preview_token');
        $issued = $this->postJson($url, $p + ['mode' => 'issue', 'preview_token' => $token])->assertCreated()->json('data');
        $this->postJson($url, $p + ['mode' => 'issue'])->assertOk()->assertJsonPath('data.replayed', true);
        $period = $issued['period_id'];
        $before = DB::table('fee_invoice_items')->orderBy('id')->get()->toJson();
        $path = self::TR."/reconciliation?period_id={$period}&fee_head_id={$transportHead}";
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.student_id', $student)
            ->assertJsonPath('data.0.status', 'matched')->assertJsonPath('data.0.expected_paisa', 75050)
            ->assertJsonPath('data.1.status', 'charge_without_allocation')->assertJsonPath('summary.difference_paisa', 75050);
        $this->getJson($path.'&q=Walker')->assertOk()->assertJsonPath('summary.compared', 1);
        $this->assertSame($before, DB::table('fee_invoice_items')->orderBy('id')->get()->toJson());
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
