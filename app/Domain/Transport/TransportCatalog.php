<?php

namespace App\Domain\Transport;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TransportCatalog
{
    private const TABLES = ['vehicles' => 'transport_vehicles', 'drivers' => 'transport_drivers',
        'routes' => 'transport_routes', 'stops' => 'transport_stops'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function list(User $actor, string $kind, array $input): array
    {
        TransportAccess::require($actor);
        $isStop = $kind === 'stops';
        $data = StudentData::validate($input, TransportAccess::paging()
            + ($isStop ? ['route_id' => StudentData::id()] : ['active' => ['sometimes', 'in:yes,no']]));
        $table = self::TABLES[$kind];
        $query = StudentData::scoped($table, $actor->school_id)->orderBy($isStop ? 'position' : 'name')->orderBy('id');
        if ($isStop) {
            StudentData::find('transport_routes', $actor->school_id, $data['route_id']);
            $query->where('route_id', $data['route_id']);
        } elseif (isset($data['active'])) {
            $query->where('is_active', $data['active'] === 'yes');
        }
        StudentData::search($query, ['name', self::codeKey($kind)], $data['q'] ?? null);

        return StudentData::page($query, $data, fn (array $rows) => array_map(fn (object $r) => self::project($kind, $r), $rows));
    }

    public function save(User $actor, string $kind, ?int $id, array $input): array
    {
        TransportAccess::require($actor, true);
        $table = self::TABLES[$kind];
        $body = StudentData::validate($input, $this->rules($kind, $id === null));
        $code = self::codeKey($kind);
        $isStop = $kind === 'stops';
        if (isset($body[$code])) {
            $body[$code] = strtoupper($body[$code]);
        }

        return $this->access->write($actor, function (School $school, User $current) use ($kind, $id, $table, $body, $isStop, $code): array {
            TransportAccess::require($current, true);
            $scope = (int) $school->id;
            $previous = $id === null ? null : StudentData::find($table, $scope, $id);
            if ($isStop) {
                $route = StudentData::find('transport_routes', $scope, $previous->route_id ?? $body['route_id']);
                StudentData::require((bool) $route->is_active, 'route_id', 'Choose an active route.');
                abort_if(StudentData::scoped('transport_route_runs', $scope)->where('route_id', $route->id)->exists(), 409,
                    'This route already has service history. Create a new route code to change its stops.');
                $unique = StudentData::scoped($table, $scope)->where('route_id', $route->id)->when($id !== null, fn ($q) => $q->where('id', '<>', $id));
                StudentData::require(! (clone $unique)->where('position', $body['position'])->exists(),
                    'position', 'Choose a stop position not already used in this route.');
            } else {
                $unique = StudentData::scoped($table, $scope)->when($id !== null, fn ($q) => $q->where('id', '<>', $id));
                if ($previous !== null) {
                    $runKey = ['vehicles' => 'vehicle_id', 'drivers' => 'driver_id', 'routes' => 'route_id'][$kind];
                    $runs = StudentData::scoped('transport_route_runs', $scope)->where($runKey, $id);
                    $latest = (clone $runs)->whereColumn('ends_on', '>', 'starts_on')->max('ends_on');
                    if ($runs->exists()) {
                        // Identity, ordering and names are frozen for historical passenger rosters.
                        $mutable = match ($kind) {
                            'vehicles' => ['is_active', 'safety_valid_until'],
                            'drivers' => ['is_active', 'license_valid_until'],
                            default => ['is_active'],
                        };
                        foreach (array_diff(array_keys($body), $mutable) as $field) {
                            abort_unless((string) $body[$field] === (string) $previous->$field, 409,
                                'A previous run references this record. Create a new record to change its historical details.');
                        }
                        if (array_key_exists('is_active', $body) && ! $body['is_active']) {
                            abort_if($latest !== null && $latest > StudentData::today($school), 409, 'End active and future runs before retiring this record.');
                        }
                        $dateKey = ['drivers' => 'license_valid_until', 'vehicles' => 'safety_valid_until'][$kind] ?? null;
                        if ($dateKey !== null && $latest !== null && isset($body[$dateKey])) {
                            $requiredThrough = CarbonImmutable::parse($latest, 'UTC')->subDay()->toDateString();
                            StudentData::require($body[$dateKey] >= $requiredThrough, $dateKey, 'The renewal must cover every assigned service day.');
                        }
                        if ($dateKey === 'safety_valid_until' && $previous->{$dateKey} !== null) {
                            StudentData::require($body[$dateKey] !== null, $dateKey, 'Keep a documented safety date for this assigned vehicle.');
                        }
                    }
                }
            }
            StudentData::require(! $unique->where($code, $body[$code])->exists(), $code, 'This code is already in use.');
            if ($kind === 'drivers' && isset($body['staff_id'])) {
                $staff = StudentData::find('staff', $scope, $body['staff_id']);
                StudentData::require((bool) $staff->is_active || ($previous?->staff_id === $staff->id), 'staff_id', 'Choose an active staff record.');
                StudentData::require(! StudentData::scoped($table, $scope)->where('staff_id', $staff->id)
                    ->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->exists(), 'staff_id', 'There is already a driver record for this staff member.');
            }
            if ($id === null) {
                $id = StudentData::insert($table, $scope, $body);
                $event = 'created';
            } else {
                StudentData::update($table, $scope, $id, $body);
                $event = 'updated';
            }
            Audit::record($scope, $current->id, 'transport.catalog_'.$event, $table, $id);

            return self::project($kind, StudentData::find($table, $scope, $id));
        });
    }

    public function staff(User $actor, array $input): array
    {
        TransportAccess::require($actor, true);
        $filter = StudentData::validate($input, TransportAccess::paging());
        $query = DB::table('staff')->where('school_id', $actor->school_id)->where('is_active', true)
            ->select('id', 'name', 'employee_no')->orderBy('name')->orderBy('id');
        StudentData::search($query, ['name', 'employee_no'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map(fn (object $r) => StudentData::fields($r, ['id', 'name', 'employee_no']), $rows));
    }

    private function rules(string $kind, bool $new): array
    {
        $name = ['name' => ['required', 'string', 'max:100']];
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'];
        $active = ['is_active' => ['required', 'boolean']];
        $base = [self::codeKey($kind) => TransportAccess::code()] + $name;

        return $base + match ($kind) {
            'vehicles' => ['seats' => ['required', 'integer', 'between:1,250'], 'safety_valid_until' => ['present', 'nullable', ...array_slice($date, 1)]] + $active,
            'drivers' => ['staff_id' => ['present', 'nullable', 'integer', 'min:1'], 'license_valid_until' => $date] + $active,
            'routes' => ['direction' => ['required', 'in:inbound,outbound']] + $active,
            default => ['position' => ['required', 'integer', 'between:1,100']] + ($new ? ['route_id' => StudentData::id()] : []),
        };
    }

    private static function codeKey(string $kind): string
    {
        return $kind === 'vehicles' ? 'registration_no' : 'code';
    }

    private static function project(string $kind, object $row): array
    {
        $data = StudentData::fields($row, ['id', 'name', self::codeKey($kind), ...match ($kind) {
            'vehicles' => ['is_active', 'seats', 'safety_valid_until'],
            'drivers' => ['is_active', 'staff_id', 'license_valid_until'],
            'routes' => ['is_active', 'direction'],
            default => ['route_id', 'position'],
        }]);
        foreach (['seats', 'position'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }
        if (isset($data['is_active'])) {
            $data['is_active'] = (bool) $data['is_active'];
        }

        return $data;
    }
}
