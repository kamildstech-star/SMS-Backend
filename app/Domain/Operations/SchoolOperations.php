<?php

namespace App\Domain\Operations;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData as Data;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;

final class SchoolOperations
{
    private const EVENTS = 'ops_events';

    private const CASES = 'ops_discipline_cases';

    private const HISTORY = 'ops_discipline_revisions';

    private const EVENT_FIELDS = ['id', 'title', 'location', 'description', 'starts_on', 'ends_on', 'status', 'version', 'cancel_reason'];

    private const CASE_FIELDS = ['id', 'student_id', 'student_name', 'admission_no', 'occurred_on', 'category', 'status', 'version'];

    public function __construct(private readonly AccessAdministration $writes) {}

    public function events(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::VIEW);
        $f = Data::validate($input, OperationsAccess::filters() + [
            'status' => ['sometimes', 'in:scheduled,cancelled'], 'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'from' => ['sometimes', ...Data::date()], 'to' => ['sometimes', ...Data::date()],
        ]);
        Data::require(! isset($f['from'], $f['to']) || $f['from'] <= $f['to'], 'to', 'End date must not precede the start date.');
        $q = Data::scoped(self::EVENTS, (int) $actor->school_id)->orderByDesc('starts_on')->orderByDesc('id');
        $q->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->when(isset($f['from']), fn ($q) => $q->where('ends_on', '>=', $f['from']))
            ->when(isset($f['to']), fn ($q) => $q->where('starts_on', '<=', $f['to']));
        Data::search($q, ['title', 'location'], $f['q'] ?? null);

        return Data::page($q, $f, fn ($rows) => array_map(fn ($row) => Data::fields($row, self::EVENT_FIELDS), $rows));
    }

    public function saveEvent(User $actor, ?int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::VIEW, OperationsAccess::MANAGE);
        $d = Data::validate($input, ['title' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:600'],
            'location' => ['nullable', 'string', 'max:120'], 'starts_on' => Data::date(), 'ends_on' => Data::date()]
            + ($id === null ? [] : ['expected_version' => OperationsAccess::version()]));
        Data::require($d['starts_on'] <= $d['ends_on'], 'ends_on', 'End date must not precede the start date.');

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d): array {
            OperationsAccess::require($current, OperationsAccess::VIEW, OperationsAccess::MANAGE);
            $fields = array_diff_key($d, ['expected_version' => true]);
            if ($id === null) {
                $saved = Data::insert(self::EVENTS, $school->id, $fields + ['created_by' => $current->id]);
            } else {
                $row = Data::find(self::EVENTS, $school->id, $id);
                abort_unless($row->status === 'scheduled' && $row->version === $d['expected_version'], 409, 'Only the current version of a scheduled event can be edited.');
                Data::update(self::EVENTS, $school->id, $id, $fields + ['version' => $row->version + 1]);
                $saved = $id;
            }
            Audit::record($school->id, $current->id, $id === null ? 'operations.event_created' : 'operations.event_updated', self::EVENTS, $saved);

            return Data::fields(Data::find(self::EVENTS, $school->id, $saved), self::EVENT_FIELDS);
        });
    }

    public function cancel(User $actor, int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::VIEW, OperationsAccess::MANAGE);
        $d = Data::validate($input, ['expected_version' => OperationsAccess::version(), 'reason' => ['required', 'string', 'max:300']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d): array {
            OperationsAccess::require($current, OperationsAccess::VIEW, OperationsAccess::MANAGE);
            $row = Data::find(self::EVENTS, $school->id, $id);
            abort_unless($row->status === 'scheduled' && $row->version === $d['expected_version'], 409, 'Only the current version of a scheduled event can be cancelled.');
            Data::update(self::EVENTS, $school->id, $id, ['status' => 'cancelled', 'version' => $row->version + 1,
                'cancelled_by' => $current->id, 'cancelled_at' => now(), 'cancel_reason' => $d['reason']]);
            Audit::record($school->id, $current->id, 'operations.event_cancelled', self::EVENTS, $id);

            return Data::fields(Data::find(self::EVENTS, $school->id, $id), self::EVENT_FIELDS);
        });
    }

    public function pupilOptions(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::DISCIPLINE, OperationsAccess::CASES);
        $f = Data::validate($input, ['q' => ['required', 'string', 'min:2', 'max:100']] + OperationsAccess::filters());
        $q = Data::scoped('students', (int) $actor->school_id)->select(['id', 'name', 'admission_no'])->orderBy('name')->orderBy('id');
        Data::search($q, ['name', 'admission_no'], $f['q']);

        return Data::page($q, $f, fn ($rows) => array_map(fn ($row) => Data::fields($row, ['id', 'name', 'admission_no']), $rows));
    }

    public function cases(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::DISCIPLINE);
        $f = Data::validate($input, OperationsAccess::filters() + [
            'student_id' => ['sometimes', ...Data::id()], 'status' => ['sometimes', 'in:open,resolved'],
        ]);
        $q = Data::scoped(self::CASES, (int) $actor->school_id)
            ->join('students', fn ($join) => $join->on('students.school_id', '=', self::CASES.'.school_id')->on('students.id', '=', self::CASES.'.student_id'))
            ->select(self::CASES.'.id', self::CASES.'.student_id', self::CASES.'.occurred_on', self::CASES.'.category',
                self::CASES.'.status', self::CASES.'.version', 'students.name as student_name', 'students.admission_no')
            ->orderByDesc(self::CASES.'.occurred_on')->orderByDesc(self::CASES.'.id');
        foreach (['student_id', 'status'] as $field) {
            if (isset($f[$field])) {
                $q->where(self::CASES.'.'.$field, $f[$field]);
            }
        }

        return Data::page($q, $f, fn ($rows) => array_map(fn ($row) => Data::fields($row, self::CASE_FIELDS), $rows));
    }

    public function detail(User $actor, int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::DISCIPLINE);
        $f = Data::validate($input, OperationsAccess::filters());
        $school = (int) $actor->school_id;
        $case = Data::find(self::CASES, $school, $id);
        $student = Data::find('students', $school, $case->student_id);
        $history = Data::scoped(self::HISTORY, $school)->where('case_id', $id)->orderByDesc('version');

        return ['data' => Data::fields($case, [...self::CASE_FIELDS, 'summary', 'created_at']) +
            ['student_name' => $student->name, 'admission_no' => $student->admission_no],
            'history' => Data::page($history, $f, fn ($rows) => array_map(
                fn ($row) => Data::fields($row, ['version', 'status', 'reason', 'created_at', 'created_by']), $rows))];
    }

    public function createCase(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::DISCIPLINE, OperationsAccess::CASES);
        $d = Data::validate($input, ['student_id' => Data::id(), 'occurred_on' => Data::date(),
            'category' => ['required', 'string', 'max:80'], 'summary' => ['required', 'string', 'max:2400']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($d): array {
            OperationsAccess::require($current, OperationsAccess::DISCIPLINE, OperationsAccess::CASES);
            $student = Data::find('students', $school->id, $d['student_id']);
            Data::require($d['occurred_on'] <= Data::today($school) && $d['occurred_on'] >= $student->date_of_birth,
                'occurred_on', 'Enter an incident date within the student record and no later than today.');
            $id = Data::insert(self::CASES, $school->id, $d + ['created_by' => $current->id]);
            Audit::record($school->id, $current->id, 'operations.discipline_opened', self::CASES, $id);

            return Data::fields(Data::find(self::CASES, $school->id, $id), self::CASE_FIELDS);
        });
    }

    public function transitionCase(User $actor, int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::DISCIPLINE, OperationsAccess::CASES);
        $d = Data::validate($input, ['expected_version' => OperationsAccess::version(), 'action' => ['required', 'in:resolve,reopen'],
            'reason' => ['required', 'string', 'max:600']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d): array {
            OperationsAccess::require($current, OperationsAccess::DISCIPLINE, OperationsAccess::CASES);
            $case = Data::find(self::CASES, $school->id, $id);
            $status = $d['action'] === 'resolve' ? 'resolved' : 'open';
            abort_unless($case->version === $d['expected_version'] && $status !== $case->status, 409, 'Reload the current case before changing its status.');
            $next = $case->version + 1;
            Data::insert(self::HISTORY, $school->id, ['case_id' => $id, 'version' => $next, 'status' => $status, 'reason' => $d['reason'], 'created_by' => $current->id]);
            Data::update(self::CASES, $school->id, $id, ['status' => $status, 'version' => $next]);
            Audit::record($school->id, $current->id, 'operations.discipline_'.$d['action'], self::CASES, $id, ['version' => $next]);

            return Data::fields(Data::find(self::CASES, $school->id, $id), self::CASE_FIELDS);
        });
    }
}
