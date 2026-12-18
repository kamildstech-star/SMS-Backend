<?php

namespace App\Domain\Transport;

use App\Domain\Access\AccessAdministration;
use App\Domain\Fees\FeeBillingData;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class TransportSchedule
{
    private const RUN = 'transport_route_runs';

    private const SEAT = 'student_transport_assignments';

    private const RUN_FIELDS = ['id', 'route_id', 'vehicle_id', 'driver_id', 'code', 'starts_on', 'ends_on', 'starts_at',
        'ends_at', 'seat_capacity', 'monthly_fee_paisa', 'version', 'route_name', 'direction', 'vehicle_name', 'driver_name',
        'driver_staff_inactive'];

    private const SEAT_FIELDS = ['id', 'student_id', 'year_id', 'enrollment_id', 'route_id', 'run_id', 'pickup_stop_id', 'dropoff_stop_id',
        'direction', 'starts_on', 'ends_on', 'monthly_fee_paisa', 'version', 'student_name', 'admission_no', 'route_name', 'run_code',
        'pickup_name', 'dropoff_name', 'enrollment_ends_on'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function runs(User $actor, array $input): array
    {
        TransportAccess::require($actor);
        $filter = StudentData::validate($input, TransportAccess::paging() + [
            'route_id' => ['sometimes', ...StudentData::id()], 'on' => ['sometimes', ...StudentData::date()],
        ]);
        $school = (int) $actor->school_id;
        if (isset($filter['route_id'])) {
            StudentData::find('transport_routes', $school, $filter['route_id']);
        }
        $query = DB::table(self::RUN.' as run')->where('run.school_id', $school)
            ->join('transport_routes as route', fn (JoinClause $j) => self::scopedJoin($j, 'run', 'route', 'route_id'))
            ->join('transport_vehicles as vehicle', fn (JoinClause $j) => self::scopedJoin($j, 'run', 'vehicle', 'vehicle_id'))
            ->join('transport_drivers as driver', fn (JoinClause $j) => self::scopedJoin($j, 'run', 'driver', 'driver_id'))
            ->leftJoin('staff as linked_driver', fn (JoinClause $j) => self::scopedJoin($j, 'driver', 'linked_driver', 'staff_id'))
            ->when(isset($filter['route_id']), fn (Builder $q) => $q->where('run.route_id', $filter['route_id']))
            ->when(isset($filter['on']), fn (Builder $q) => $q->where('run.starts_on', '<=', $filter['on'])->where('run.ends_on', '>', $filter['on']))
            ->orderByDesc('run.starts_on')->orderByDesc('run.id')
            ->select('run.*', 'route.name as route_name', 'route.direction', 'vehicle.name as vehicle_name', 'driver.name as driver_name')
            ->selectRaw('CASE WHEN linked_driver.id IS NOT NULL AND linked_driver.is_active = 0 THEN 1 ELSE 0 END AS driver_staff_inactive');
        StudentData::search($query, ['run.code', 'route.name', 'vehicle.registration_no', 'driver.name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map(fn (object $row) => self::project($row, self::RUN_FIELDS), $rows));
    }

    public function createRun(User $actor, array $input): array
    {
        TransportAccess::require($actor, true);
        $data = StudentData::validate($input, ['route_id' => StudentData::id(), 'vehicle_id' => StudentData::id(),
            'driver_id' => StudentData::id(), 'code' => TransportAccess::code(), 'starts_on' => StudentData::date(),
            'ends_on' => StudentData::date(), 'starts_at' => ['required', 'date_format:H:i'], 'ends_at' => ['required', 'date_format:H:i'],
            'monthly_fee_paisa' => FeeBillingData::money()]);
        $data['code'] = strtoupper($data['code']);
        $data['starts_at'] .= ':00';
        $data['ends_at'] .= ':00';

        return $this->access->write($actor, function (School $school, User $current) use ($data): array {
            TransportAccess::require($current, true);
            $scope = (int) $school->id;
            self::newInterval($school, $data);
            StudentData::require($data['ends_at'] > $data['starts_at'], 'ends_at', 'Use a same-day time window with an end after the start.');
            $route = StudentData::find('transport_routes', $scope, $data['route_id']);
            $vehicle = StudentData::find('transport_vehicles', $scope, $data['vehicle_id']);
            $driver = StudentData::find('transport_drivers', $scope, $data['driver_id']);
            foreach (['route_id' => $route, 'vehicle_id' => $vehicle, 'driver_id' => $driver] as $field => $row) {
                StudentData::require((bool) $row->is_active, $field, 'Choose an active record.');
            }
            StudentData::require(StudentData::scoped('transport_stops', $scope)->where('route_id', $route->id)->count() >= 2,
                'route_id', 'Configure at least two ordered stops before scheduling service.');
            $lastDay = CarbonImmutable::parse($data['ends_on'], 'UTC')->subDay()->toDateString();
            StudentData::require($driver->license_valid_until >= $lastDay, 'driver_id', 'The driver license does not cover the complete service range.');
            StudentData::require($vehicle->safety_valid_until === null || $vehicle->safety_valid_until >= $lastDay, 'vehicle_id',
                'The vehicle safety record does not cover the complete service range.');
            if ($driver->staff_id !== null) {
                $staff = StudentData::find('staff', $scope, $driver->staff_id);
                StudentData::require((bool) $staff->is_active, 'driver_id', 'The linked staff member is inactive.');
            }
            foreach (['vehicle_id', 'driver_id'] as $field) {
                $overlaps = StudentData::scoped(self::RUN, $scope)->where($field, $data[$field])
                    ->where('starts_on', '<', $data['ends_on'])->where('ends_on', '>', $data['starts_on'])
                    ->whereColumn('ends_on', '>', 'starts_on')
                    ->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])->exists();
                StudentData::require(! $overlaps, $field, 'This resource already has a service run that overlaps these dates and times.');
            }
            StudentData::require(! StudentData::scoped(self::RUN, $scope)->where('route_id', $route->id)
                ->where('code', $data['code'])->where('starts_on', $data['starts_on'])->exists(),
                'code', 'This route already has a run with this code and start date.');
            $id = StudentData::insert(self::RUN, $scope, $data + ['seat_capacity' => $vehicle->seats]);
            Audit::record($scope, $current->id, 'transport.run_scheduled', self::RUN, $id);

            return self::project(StudentData::find(self::RUN, $scope, $id), self::RUN_FIELDS);
        });
    }

    public function seats(User $actor, array $input): array
    {
        TransportAccess::require($actor);
        $filter = StudentData::validate($input, TransportAccess::paging() + [
            'run_id' => ['sometimes', ...StudentData::id()], 'on' => ['sometimes', ...StudentData::date()],
        ]);
        $scope = (int) $actor->school_id;
        if (isset($filter['run_id'])) {
            StudentData::find(self::RUN, $scope, $filter['run_id']);
        }
        $query = self::seatQuery($scope)
            ->join('students as student', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'student', 'student_id'))
            ->join('transport_route_runs as run', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'run', 'run_id'))
            ->join('transport_routes as route', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'route', 'route_id'))
            ->join('transport_stops as pickup', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'pickup', 'pickup_stop_id'))
            ->join('transport_stops as dropoff', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'dropoff', 'dropoff_stop_id'))
            ->when(isset($filter['run_id']), fn (Builder $q) => $q->where('seat.run_id', $filter['run_id']))
            ->when(isset($filter['on']), fn (Builder $q) => self::effective($q, $filter['on']))
            ->select('seat.*', 'enrollment.ends_on as enrollment_ends_on', 'student.name as student_name', 'student.admission_no',
                'route.name as route_name', 'run.code as run_code', 'pickup.name as pickup_name', 'dropoff.name as dropoff_name')
            ->orderByDesc('seat.starts_on')->orderByDesc('seat.id');
        StudentData::search($query, ['student.name', 'student.admission_no', 'run.code', 'route.name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map(fn (object $r) => self::project($r, self::SEAT_FIELDS), $rows));
    }

    public function createSeat(User $actor, array $input): array
    {
        TransportAccess::require($actor, true);
        $data = StudentData::validate($input, ['run_id' => StudentData::id(), 'enrollment_id' => StudentData::id(),
            'pickup_stop_id' => StudentData::id(), 'dropoff_stop_id' => StudentData::id(),
            'starts_on' => StudentData::date(), 'ends_on' => StudentData::date()]);

        return $this->access->write($actor, function (School $school, User $current) use ($data): array {
            TransportAccess::require($current, true);
            $scope = (int) $school->id;
            self::newInterval($school, $data);
            $run = StudentData::find(self::RUN, $scope, $data['run_id']);
            $route = StudentData::find('transport_routes', $scope, $run->route_id);
            $driver = StudentData::find('transport_drivers', $scope, $run->driver_id);
            if ($driver->staff_id !== null) {
                $staff = StudentData::find('staff', $scope, $driver->staff_id);
                StudentData::require((bool) $staff->is_active, 'run_id', 'This run’s linked driver is inactive. Arrange replacement service before allocating a seat.');
            }
            $enrollment = StudentData::find('enrollments', $scope, $data['enrollment_id']);
            $year = StudentData::find('academic_years', $scope, $enrollment->year_id);
            $student = StudentData::find('students', $scope, $enrollment->student_id);
            StudentData::require($data['starts_on'] >= $run->starts_on && $data['ends_on'] <= $run->ends_on,
                'ends_on', 'The entire allocation must fit inside the route run.');
            StudentData::require($year->status === 'open' && $enrollment->status === 'active' && $student->status === 'active'
                && $data['starts_on'] >= max($enrollment->starts_on, $year->starts_on)
                && $data['ends_on'] <= min($enrollment->ends_on ?? $year->ends_on, $year->ends_on),
                'enrollment_id', 'Choose an active enrollment and an allocation entirely within its open academic year.');
            self::continuousPlacement($scope, (int) $enrollment->id, $data['starts_on'], $data['ends_on']);
            $pickup = StudentData::find('transport_stops', $scope, $data['pickup_stop_id']);
            $dropoff = StudentData::find('transport_stops', $scope, $data['dropoff_stop_id']);
            StudentData::require($pickup->route_id === $run->route_id, 'pickup_stop_id', 'Choose a pickup stop on this run’s route.');
            StudentData::require($dropoff->route_id === $run->route_id && $dropoff->position > $pickup->position,
                'dropoff_stop_id', 'Choose a later stop on the same route.');
            $effective = self::seatQuery($scope)
                ->where('seat.starts_on', '<', $data['ends_on'])->where('seat.ends_on', '>', $data['starts_on'])
                ->whereColumn('seat.ends_on', '>', 'seat.starts_on')
                ->where(fn (Builder $q) => $q->whereNull('enrollment.ends_on')->orWhere('enrollment.ends_on', '>', $data['starts_on']));
            $already = (clone $effective)->where('seat.student_id', $student->id)->where('seat.direction', $route->direction)->exists();
            $exact = StudentData::scoped(self::SEAT, $scope)->where('student_id', $student->id)->where('direction', $route->direction)
                ->where('effective_starts_on', $data['starts_on'])->exists();
            abort_if($already || $exact, 409, 'This student already has transport evidence for the same direction and overlapping service dates.');
            self::ensureCapacity($effective, (int) $run->id, (int) $run->seat_capacity, $data['starts_on'], $data['ends_on']);
            $id = StudentData::insert(self::SEAT, $scope, $data + ['year_id' => $year->id, 'student_id' => $student->id,
                'route_id' => $route->id, 'direction' => $route->direction,
                'monthly_fee_paisa' => $run->monthly_fee_paisa, 'created_by' => $current->id]);
            Audit::record($scope, $current->id, 'transport.seat_allocated', self::SEAT, $id, ['run_id' => (int) $run->id]);

            return self::project(StudentData::find(self::SEAT, $scope, $id), self::SEAT_FIELDS);
        });
    }

    public function close(User $actor, bool $run, int $id, array $input): array
    {
        TransportAccess::require($actor, true);
        $data = StudentData::validate($input, ['ends_on' => StudentData::date(), 'expected_version' => StudentData::id(),
            'reason' => ['required', 'string', 'min:3', 'max:500']]);
        $table = $run ? self::RUN : self::SEAT;

        return $this->access->write($actor, function (School $school, User $current) use ($run, $table, $id, $data): array {
            TransportAccess::require($current, true);
            $scope = (int) $school->id;
            $old = StudentData::find($table, $scope, $id);
            abort_unless((int) $old->version === $data['expected_version'], 409, 'This transport record changed. Reload before ending it.');
            StudentData::require($data['ends_on'] >= max(StudentData::today($school), $old->starts_on) && $data['ends_on'] < $old->ends_on,
                'ends_on', 'Choose a current or future first day off service, earlier than the existing end.');
            if ($run) {
                // Withdrawal/graduation may have already ended a nominally longer allocation.
                // Preserve that allocation's original service window as historical evidence.
                $after = $data['ends_on'];
                $affected = self::seatQuery($scope)->where('seat.run_id', $id)->where('seat.ends_on', '>', $after)
                    ->whereColumn('seat.ends_on', '>', 'seat.starts_on')
                    ->where(fn (Builder $q) => $q->whereNull('enrollment.ends_on')
                        ->orWhere(fn (Builder $q) => $q->where('enrollment.ends_on', '>', $after)
                            ->whereColumn('enrollment.ends_on', '>', 'seat.starts_on')))
                    ->exists();
                abort_if($affected, 409, 'End the affected student allocations before shortening this run.');
            }
            StudentData::update($table, $scope, $id, [
                'ends_on' => $data['ends_on'], 'version' => $data['expected_version'] + 1, 'closed_by' => $current->id, 'close_reason' => $data['reason'],
            ]);
            Audit::record($scope, $current->id, 'transport.service_ended', $table, $id,
                ['former_ends_on' => $old->ends_on, 'ends_on' => $data['ends_on']]);

            return self::project(StudentData::find($table, $scope, $id), $run ? self::RUN_FIELDS : self::SEAT_FIELDS);
        });
    }

    public function enrollments(User $actor, array $input): array
    {
        TransportAccess::require($actor, true);
        $data = StudentData::validate($input, TransportAccess::paging() + ['on' => StudentData::date()]);
        $scope = (int) $actor->school_id;
        $query = DB::table('enrollments as e')->where('e.school_id', $scope)->where('e.status', 'active')
            ->join('students as student', fn (JoinClause $j) => self::scopedJoin($j, 'e', 'student', 'student_id'))
            ->join('academic_years as year', fn (JoinClause $j) => self::scopedJoin($j, 'e', 'year', 'year_id'))
            ->where('year.status', 'open')->where('student.status', 'active')->where('e.starts_on', '<=', $data['on'])
            ->where(fn (Builder $q) => $q->whereNull('e.ends_on')->orWhere('e.ends_on', '>', $data['on']))
            ->whereExists(fn (Builder $q) => self::placedOn($q, 'e', 'id', $data['on']))
            ->select('e.id', 'e.student_id', 'student.name as student_name', 'student.admission_no', 'year.name as year_name')
            ->orderBy('student.name')->orderBy('e.id');
        StudentData::search($query, ['student.name', 'student.admission_no'], $data['q'] ?? null);

        return StudentData::page($query, $data, fn (array $rows) => array_map(fn (object $r) => StudentData::fields($r,
            ['id', 'student_id', 'student_name', 'admission_no', 'year_name']), $rows));
    }

    public static function seatQuery(int $school): Builder
    {
        return DB::table(self::SEAT.' as seat')->where('seat.school_id', $school)
            ->join('enrollments as enrollment', fn (JoinClause $j) => self::scopedJoin($j, 'seat', 'enrollment', 'enrollment_id'));
    }

    public static function effective(Builder $q, string $date): Builder
    {
        return $q->where('seat.starts_on', '<=', $date)->where('seat.ends_on', '>', $date)
            ->where('enrollment.starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('enrollment.ends_on')->orWhere('enrollment.ends_on', '>', $date))
            ->whereExists(fn (Builder $q) => self::placedOn($q, 'seat', 'enrollment_id', $date))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('transport_route_runs as effective_run')
                ->whereColumn('effective_run.school_id', 'seat.school_id')->whereColumn('effective_run.id', 'seat.run_id')
                ->where('effective_run.starts_on', '<=', $date)->where('effective_run.ends_on', '>', $date))
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('academic_years as effective_year')
                ->whereColumn('effective_year.school_id', 'seat.school_id')->whereColumn('effective_year.id', 'seat.year_id')
                ->where('effective_year.starts_on', '<=', $date)->where('effective_year.ends_on', '>', $date));
    }

    public static function placedOn(Builder $q, string $table, string $column, string $date): Builder
    {
        return $q->selectRaw('1')->from('enrollment_placements as placement')->whereColumn('placement.school_id', $table.'.school_id')
            ->whereColumn('placement.enrollment_id', $table.'.'.$column)->where('placement.starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('placement.ends_on')->orWhere('placement.ends_on', '>', $date));
    }

    private static function ensureCapacity(Builder $query, int $run, int $capacity, string $start, string $end): void
    {
        $intervals = $query->where('seat.run_id', $run)->get(['seat.starts_on', 'seat.ends_on', 'enrollment.ends_on as enrollment_end']);
        $events = [];
        foreach ($intervals as $interval) {
            $from = max($start, $interval->starts_on);
            $to = min($end, $interval->ends_on, $interval->enrollment_end ?? $end);
            if ($from < $to) {
                $events[$from] = ($events[$from] ?? 0) + 1;
                $events[$to] = ($events[$to] ?? 0) - 1;
            }
        }
        ksort($events);
        $count = 0;
        foreach ($events as $delta) {
            $count += $delta;
            abort_if($count >= $capacity, 409, 'This run is already at seat capacity for part of the requested interval.');
        }
    }

    private static function continuousPlacement(int $school, int $enrollment, string $start, string $end): void
    {
        $positions = StudentData::scoped('enrollment_placements', $school)->where('enrollment_id', $enrollment)
            ->where('starts_on', '<', $end)->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $start))
            ->orderBy('starts_on')->orderBy('id')->get(['starts_on', 'ends_on']);
        $next = $start;
        foreach ($positions as $position) {
            StudentData::require(max($start, $position->starts_on) === $next, 'enrollment_id', 'Resolve enrollment gaps or overlapping placements before allocating transport.');
            $next = min($end, $position->ends_on ?? $end);
        }
        StudentData::require($next === $end, 'enrollment_id', 'The entire transport interval must have a dated school placement.');
    }

    private static function newInterval(School $school, array $data): void
    {
        StudentData::require($data['starts_on'] >= StudentData::today($school), 'starts_on', 'Transport changes cannot be backdated.');
        StudentData::require($data['starts_on'] < $data['ends_on'], 'ends_on', 'The first day off service must come after the start.');
    }

    private static function scopedJoin(JoinClause $join, string $left, string $right, string $column): JoinClause
    {
        return $join->on($right.'.school_id', '=', $left.'.school_id')->on($right.'.id', '=', $left.'.'.$column);
    }

    private static function project(object $row, array $fields): array
    {
        $data = StudentData::fields($row, $fields);
        if (isset($data['driver_staff_inactive'])) {
            $data['driver_staff_inactive'] = (bool) $data['driver_staff_inactive'];
        }
        foreach (['seat_capacity', 'monthly_fee_paisa'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }
        foreach (['starts_at', 'ends_at'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = substr($data[$key], 0, 5);
            }
        }

        return $data;
    }
}
