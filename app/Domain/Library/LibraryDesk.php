<?php

namespace App\Domain\Library;

use App\Domain\Access\AccessAdministration;
use App\Domain\Portal\PortalAccess;
use App\Domain\Students\StudentData as Data;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LibraryDesk
{
    private const BOOKS = 'library_books';

    private const COPIES = 'library_copies';

    private const LOANS = 'library_loans';

    private const POLICIES = 'library_policies';

    private const INCIDENTS = 'library_loan_incidents';

    private const RESTORATIONS = 'library_copy_restorations';

    public function __construct(private readonly AccessAdministration $writes) {}

    public function list(User $actor, string $kind, array $input): array
    {
        $this->access($actor);
        $school = $actor->school;
        $sid = (int) $school->id;
        if ($kind === 'policy') {
            $p = $this->policy($sid);

            return ['data' => $p ? $this->policyRow($p) : null];
        }
        $filter = Data::validate($input, ['q' => ['nullable', 'string', 'max:100'], 'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'between:1,100'], 'status' => ['in:open,overdue,returned,lost,damaged,active,available'],
            'kind' => ['in:student,staff']]);
        $status = $filter['status'] ?? null;
        if ($status !== null) {
            $allowed = match ($kind) {
                'books' => ['active'],
                'copies' => ['available'],
                'loans' => ['open', 'overdue', 'returned', 'lost', 'damaged'],
                default => [],
            };
            Data::require(in_array($status, $allowed, true), 'status', 'This filter does not apply to this library resource.');
        }
        Data::require($kind === 'borrowers' || ! array_key_exists('kind', $filter), 'kind', 'Borrower kind applies only to the borrower list.');
        $search = $filter['q'] ?? null;
        $today = Data::today($school);

        if ($kind === 'borrowers') {
            $this->access($actor, 'library.manage');
            $employee = ($filter['kind'] ?? 'student') === 'staff';
            $ref = $employee ? 'employee_no' : 'admission_no';
            $query = Data::scoped($employee ? 'staff' : 'students', $sid);
            $this->activeBorrowers($query, $employee);
            Data::search($query, ['name', $ref], $search);

            return Data::page($query->select('id', 'name', $ref.' as reference')->orderBy('name')->orderBy('id'), $filter, fn ($rows) => $rows);
        }

        if ($kind === 'copies') {
            $query = $this->copies($sid);
            Data::search($query, ['c.accession', 'c.shelf', 'b.title'], $search);
            if ($status === 'available') {
                $query->whereNull('l.id')->where('c.condition_status', 'good')->where('c.is_active', true)->where('b.is_active', true);
            }

            return Data::page($query->orderBy('c.accession')->orderBy('c.id'), $filter, fn ($rows) => array_map($this->copyRow(...), $rows));
        }

        if ($kind === 'books') {
            $query = Data::scoped(self::BOOKS, $sid);
            Data::search($query, ['title', 'author', 'isbn', 'category'], $search);
            if ($status === 'active') {
                $query->where('is_active', true);
            }

            return Data::page($query->orderBy('title')->orderBy('id'), $filter, fn ($rows) => array_map($this->bookRow(...), $rows));
        }

        abort_unless($kind === 'loans', 404);
        $query = $this->loans($sid);
        Data::search($query, ['loan.copy_accession', 'loan.book_title', 'loan.borrower_name', 'loan.borrower_reference'], $search);
        if ($status === 'returned') {
            $query->whereNotNull('loan.returned_on')->whereNull('incident.id');
        } elseif (in_array($status, ['lost', 'damaged'], true)) {
            $query->where('incident.condition_status', $status);
        } elseif (in_array($status, ['open', 'overdue'], true)) {
            $query->whereNull('loan.returned_on');
            if ($status === 'overdue') {
                $query->where('loan.due_on', '<', $today);
            }
        }

        return Data::page($query->orderByDesc('loan.id'), $filter,
            fn ($rows) => array_map(fn ($row) => $this->loanRow($row, $today, $actor->allows('library.manage')), $rows));
    }

    public function book(User $actor, array $input, ?int $id = null): array
    {
        $this->access($actor, 'library.manage');
        $d = Data::validate($input, [
            'title' => ['required', 'string', 'max:200'], 'author' => ['required', 'string', 'max:160'],
            'isbn' => ['nullable', 'string', 'max:32'], 'category' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'], 'expected_version' => [$id ? 'required' : 'prohibited', 'integer', 'min:1'],
        ]);

        return $this->write($actor, function (School $school, User $current) use ($d, $id): array {
            $sid = (int) $school->id;
            $payload = ['title' => $d['title'], 'author' => $d['author'], 'isbn' => $d['isbn'] ?? null, 'category' => $d['category'] ?? null];
            if ($id === null) {
                $id = Data::insert(self::BOOKS, $sid, $payload + ['is_active' => (bool) ($d['is_active'] ?? true)]);
                Audit::record($sid, $current->id, 'library.book.created', self::BOOKS, $id);
            } else {
                $previous = Data::find(self::BOOKS, $sid, $id);
                $this->version($previous, (int) $d['expected_version']);
                $active = (bool) ($d['is_active'] ?? $previous->is_active);
                abort_if(! $active && $this->copies($sid)->where('c.book_id', $id)->whereNotNull('l.id')->exists(), 409, 'Return outstanding copies before archiving the title.');
                Data::update(self::BOOKS, $sid, $id, $payload + ['is_active' => $active, 'version' => (int) $previous->version + 1]);
                Audit::record($sid, $current->id, 'library.book.updated', self::BOOKS, $id);
            }

            return $this->bookRow(Data::find(self::BOOKS, $sid, $id));
        });
    }

    public function copy(User $actor, array $input, ?int $id = null): array
    {
        $this->access($actor, 'library.manage');
        $d = Data::validate($input, [
            'book_id' => [$id ? 'prohibited' : 'required', 'integer', 'min:1'],
            'accession' => [$id ? 'prohibited' : 'required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'],
            'shelf' => ['nullable', 'string', 'max:80'], 'is_active' => ['sometimes', 'boolean'],
            'expected_version' => [$id ? 'required' : 'prohibited', 'integer', 'min:1'],
        ]);

        return $this->write($actor, function (School $school, User $current) use ($d, $id): array {
            $sid = (int) $school->id;
            if ($id === null) {
                $book = Data::find(self::BOOKS, $sid, (int) $d['book_id']);
                abort_unless($book->is_active, 409, 'Reactivate the title before adding copies.');
                $accession = strtoupper($d['accession']);
                Data::require(! Data::scoped(self::COPIES, $sid)->where('accession', $accession)->exists(), 'accession', 'This accession is already registered.');
                $id = Data::insert(self::COPIES, $sid, ['book_id' => $book->id, 'accession' => $accession,
                    'shelf' => $d['shelf'] ?? null, 'is_active' => (bool) ($d['is_active'] ?? true)]);
                Audit::record($sid, $current->id, 'library.copy.created', self::COPIES, $id);
            } else {
                $previous = Data::find(self::COPIES, $sid, $id);
                $this->version($previous, (int) $d['expected_version']);
                $active = (bool) ($d['is_active'] ?? $previous->is_active);
                abort_if(! $active && Data::scoped(self::LOANS, $sid)->where('open_copy_id', $id)->exists(), 409, 'Return the open loan before retiring this copy.');
                Data::update(self::COPIES, $sid, $id, ['shelf' => array_key_exists('shelf', $d) ? $d['shelf'] : $previous->shelf,
                    'is_active' => $active, 'version' => (int) $previous->version + 1]);
                Audit::record($sid, $current->id, 'library.copy.updated', self::COPIES, $id);
            }

            return $this->copyRow($this->copies($sid)->where('c.id', $id)->firstOrFail());
        });
    }

    public function savePolicy(User $actor, array $input): array
    {
        $this->access($actor, 'library.policy.manage');
        $d = Data::validate($input, [
            'loan_days' => ['required', 'integer', 'between:1,365'],
            'daily_fine_paisa' => ['required', 'integer', 'between:0,1000000'],
            'fine_cap_paisa' => ['required', 'integer', 'between:0,100000000'],
            'student_open_limit' => ['required', 'integer', 'between:1,1000'],
            'staff_open_limit' => ['required', 'integer', 'between:1,1000'],
            'lost_charge_paisa' => ['required', 'integer', 'between:0,100000000'],
            'damaged_charge_paisa' => ['required', 'integer', 'between:0,100000000'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ]);
        foreach (['daily_fine_paisa', 'fine_cap_paisa', 'lost_charge_paisa', 'damaged_charge_paisa'] as $amount) {
            Data::require(is_int($input[$amount]), $amount, 'Send the amount as integer paisa.');
        }
        Data::require(((int) $d['daily_fine_paisa'] === 0) === ((int) $d['fine_cap_paisa'] === 0), 'fine_cap_paisa', 'Set both fine amounts to zero or configure a positive daily amount and cap.');

        return $this->write($actor, function (School $school, User $current) use ($d): array {
            $sid = (int) $school->id;
            $version = (int) ($this->policy($sid)->version ?? 0);
            abort_unless($version === (int) $d['expected_version'], 409, 'Library policy changed. Reload before saving.');
            unset($d['expected_version']);
            $id = Data::insert(self::POLICIES, $sid, $d + ['created_by' => $current->id, 'version' => $version + 1]);
            Audit::record($sid, $current->id, 'library.policy.created', self::POLICIES, $id, ['version' => $version + 1]);

            return $this->policyRow(Data::find(self::POLICIES, $sid, $id));
        }, 'library.policy.manage');
    }

    public function issue(User $actor, array $input): array
    {
        $this->access($actor, 'library.manage');
        $d = Data::validate($input, ['copy_id' => ['required', 'integer', 'min:1'], 'borrower_kind' => ['required', 'in:student,staff'],
            'borrower_id' => ['required', 'integer', 'min:1'], 'client_key' => ['required', 'uuid']]);

        return $this->write($actor, function (School $school, User $current) use ($d): array {
            $sid = (int) $school->id;
            $today = Data::today($school);
            $emp = $d['borrower_kind'] === 'staff';
            $borrowerCol = $emp ? 'staff_id' : 'student_id';
            $key = strtolower($d['client_key']);
            $replay = $this->loans($sid)->where('loan.client_key', $key)->first();
            if ($replay) {
                abort_unless((int) $replay->issued_by === (int) $current->id && (int) $replay->$borrowerCol === (int) $d['borrower_id']
                    && (int) $replay->copy_id === (int) $d['copy_id'], 409, 'The checkout request key already belongs to a different issue.');

                return ['data' => $this->loanRow($replay, $today), 'created' => false];
            }
            $copy = $this->copies($sid)->where('c.id', $d['copy_id'])->first();
            abort_if($copy === null, 404, 'Copy not found.');
            abort_unless($copy->is_active && $copy->book_active && $copy->condition_status === 'good' && $copy->loan_id === null, 409, 'Copy is not available.');
            $borrower = Data::scoped($emp ? 'staff' : 'students', $sid)->where('id', $d['borrower_id']);
            $this->activeBorrowers($borrower, $emp);
            $borrower = $borrower->first();
            abort_if($borrower === null, 404, 'Active borrower not found.');
            $policy = $this->policy($sid);
            $limit = $policy ? ($emp ? $policy->staff_open_limit : $policy->student_open_limit) : null;
            abort_if($limit === null, 409, 'Configure the library borrowing limits before checkout.');
            $open = Data::scoped(self::LOANS, $sid)->where($borrowerCol, $borrower->id)->whereNull('returned_on')->count();
            abort_if($open >= (int) $limit, 409, 'This borrower has reached the configured open-loan limit.');
            $id = Data::insert(self::LOANS, $sid, [
                'copy_id' => $copy->id, $borrowerCol => $borrower->id, 'policy_id' => $policy->id,
                'book_title' => $copy->book_title, 'copy_accession' => $copy->accession, 'borrower_name' => $borrower->name,
                'borrower_reference' => $emp ? $borrower->employee_no : $borrower->admission_no,
                'client_key' => $key, 'issued_on' => $today, 'due_on' => CarbonImmutable::parse($today, 'UTC')->addDays((int) $policy->loan_days)->toDateString(),
                'issued_by' => $current->id,
            ]);
            Audit::record($sid, $current->id, 'library.loan.issued', self::LOANS, $id, ['copy_id' => $copy->id, 'policy_version' => $policy->version]);

            return ['data' => $this->loanRow(Data::find(self::LOANS, $sid, $id), $today), 'created' => true];
        });
    }

    public function finish(User $actor, int $id, array $input = []): array
    {
        $this->access($actor, 'library.manage');
        Data::validate($input, []);

        return $this->close($actor, $id, null, null);
    }

    public function incident(User $actor, int $id, array $input): array
    {
        $this->access($actor, 'library.manage');
        $d = Data::validate($input, ['condition' => ['required', 'in:lost,damaged'], 'reason' => ['required', 'string', 'max:500']]);
        $reason = trim($d['reason']);
        Data::require($reason !== '', 'reason', 'Enter an incident reason.');

        return $this->close($actor, $id, $d['condition'], $reason);
    }

    private function close(User $actor, int $id, ?string $condition, ?string $reason): array
    {
        return $this->write($actor, function (School $school, User $current) use ($id, $condition, $reason): array {
            $sid = (int) $school->id;
            $loan = $this->loans($sid)->where('loan.id', $id)->first();
            abort_if($loan === null, 404, 'Loan not found.');
            $today = Data::today($school);
            if ($loan->returned_on !== null) {
                abort_unless($condition === $loan->incident_status && ($condition === null
                    || ($reason === $loan->incident_reason && (int) $loan->incident_actor_id === (int) $current->id)), 409,
                    'This loan is already closed with a different outcome.');

                return $this->loanRow($loan, $today);
            }

            abort_if($today < $loan->issued_on, 409, 'School date is before the original checkout date.');
            $policy = Data::find(self::POLICIES, $sid, (int) $loan->policy_id);
            $late = $this->lateDays($loan->due_on, $today);
            $fine = min($late * (int) $policy->daily_fine_paisa, (int) $policy->fine_cap_paisa);
            // The historic returned_on column releases the generated open-copy key. The incident record is authoritative
            // for disposition; API returned_on is null for a loss and closed_on always gives the actual closing date.
            Data::update(self::LOANS, $sid, $id, ['returned_on' => $today, 'late_days' => $late, 'assessed_fine_paisa' => $fine, 'returned_by' => $current->id]);
            $evidence = ['late_days' => $late, 'assessed_fine_paisa' => $fine];
            if ($condition !== null) {
                $copy = Data::find(self::COPIES, $sid, (int) $loan->copy_id);
                abort_unless($copy->condition_status === 'good', 409, 'Review the copy condition before closing this loan.');
                $charge = $condition === 'lost' ? $policy->lost_charge_paisa : $policy->damaged_charge_paisa;
                // A historic policy had no incident charge. Record that as null rather than inventing an amount.
                $incident = Data::insert(self::INCIDENTS, $sid, ['loan_id' => $id, 'condition_status' => $condition,
                    'reason' => $reason, 'assessed_charge_paisa' => $charge, 'recorded_on' => $today, 'actor_id' => $current->id]);
                Data::update(self::COPIES, $sid, $copy->id, ['condition_status' => $condition, 'version' => (int) $copy->version + 1]);
                $evidence += ['incident_id' => $incident, 'assessed_incident_paisa' => $charge];
            }
            Audit::record($sid, $current->id, 'library.loan.'.($condition ?? 'returned'), self::LOANS, $id, $evidence);

            return $this->loanRow($this->loans($sid)->where('loan.id', $id)->firstOrFail(), $today);
        });
    }

    public function restoreCopy(User $actor, int $id, array $input): array
    {
        $this->access($actor, 'library.manage');
        $d = Data::validate($input, ['expected_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500']]);
        $reason = trim($d['reason']);
        Data::require($reason !== '', 'reason', 'Record how the copy was recovered or cleared for reuse.');

        return $this->write($actor, function (School $school, User $current) use ($id, $d, $reason): array {
            $sid = (int) $school->id;
            $copy = Data::find(self::COPIES, $sid, $id);
            $prior = $this->loans($sid)->where('loan.copy_id', $id)->whereNotNull('incident.id')->orderByDesc('incident.id')->first();
            abort_if($prior === null, 409, 'No loan incident exists for this copy.');
            // An exact retry cannot create a second restoration or alter a subsequent copy state.
            if ($prior->restored_on !== null) {
                abort_unless((int) $prior->restored_by === (int) $current->id && $prior->restoration_reason === $reason
                    && (int) $prior->restoration_version === $d['expected_version'], 409, 'This incident has already been restored.');

                return $this->copyRow($this->copies($sid)->where('c.id', $id)->firstOrFail());
            }
            $this->version($copy, $d['expected_version']);
            abort_unless($copy->condition_status === $prior->incident_status, 409, 'Refresh the current copy condition.');
            $today = Data::today($school);
            abort_if($today < $prior->returned_on, 409, 'School date is before the original incident.');
            $restoration = Data::insert(self::RESTORATIONS, $sid, ['incident_id' => $prior->incident_id,
                'reason' => $reason, 'recorded_on' => $today, 'expected_version' => $d['expected_version'], 'actor_id' => $current->id]);
            Data::update(self::COPIES, $sid, $id, ['condition_status' => 'good', 'version' => (int) $copy->version + 1]);
            Audit::record($sid, $current->id, 'library.copy.restored', self::COPIES, $id, ['incident_id' => $prior->incident_id, 'restoration_id' => $restoration]);

            return $this->copyRow($this->copies($sid)->where('c.id', $id)->firstOrFail());
        });
    }

    private function loans(int $school): Builder
    {
        return DB::table(self::LOANS.' as loan')->where('loan.school_id', $school)
            ->leftJoin(self::INCIDENTS.' as incident', fn ($j) => $j->on('incident.school_id', '=', 'loan.school_id')->on('incident.loan_id', '=', 'loan.id'))
            ->leftJoin(self::RESTORATIONS.' as restored', fn ($j) => $j->on('restored.school_id', '=', 'incident.school_id')->on('restored.incident_id', '=', 'incident.id'))
            ->select(['loan.*', 'incident.id as incident_id', 'incident.condition_status as incident_status', 'incident.reason as incident_reason',
                'incident.actor_id as incident_actor_id', 'incident.assessed_charge_paisa', 'restored.recorded_on as restored_on',
                'restored.actor_id as restored_by', 'restored.reason as restoration_reason', 'restored.expected_version as restoration_version']);
    }

    private function copies(int $school): Builder
    {
        return DB::table(self::COPIES.' as c')->where('c.school_id', $school)
            ->join(self::BOOKS.' as b', fn ($join) => $join->on('b.school_id', '=', 'c.school_id')->on('b.id', '=', 'c.book_id'))
            ->leftJoin(self::LOANS.' as l', fn ($join) => $join->on('l.school_id', '=', 'c.school_id')->on('l.open_copy_id', '=', 'c.id'))
            ->select(['c.*', 'b.title as book_title', 'b.is_active as book_active', 'l.id as loan_id']);
    }

    private function activeBorrowers(Builder $query, bool $employee): void
    {
        if ($employee) {
            $query->where('is_active', true);
        } else {
            $query->where('status', 'active');
        }
    }

    private function policy(int $school): ?object
    {
        return Data::scoped(self::POLICIES, $school)->orderByDesc('version')->first();
    }

    private function lateDays(string $due, string $on): int
    {
        return max(0, (int) CarbonImmutable::parse($due, 'UTC')->diffInDays(CarbonImmutable::parse($on, 'UTC')));
    }

    private function version(object $record, int $expected): void
    {
        abort_unless((int) $record->version === $expected, 409, 'This record changed. Reload before saving.');
    }

    private function access(User $actor, ?string $permission = null): void
    {
        abort_unless(! PortalAccess::hasFamilyRole($actor) && $actor->allows('library.view') && ($permission === null || $actor->allows($permission)), 403, 'You do not have permission for this library operation.');
    }

    private function write(User $actor, Closure $operation, string $permission = 'library.manage'): array
    {
        $this->access($actor, $permission);

        return $this->writes->write($actor, function (School $school, User $current) use ($operation, $permission): array {
            $this->access($current, $permission);

            return $operation($school, $current);
        });
    }

    private function bookRow(object $row): array
    {
        return Data::fields($row, ['id', 'title', 'author', 'isbn', 'category', 'version']) + ['is_active' => (bool) $row->is_active];
    }

    private function copyRow(object $row): array
    {
        return Data::fields($row, ['id', 'book_id', 'book_title', 'accession', 'shelf', 'loan_id', 'version', 'condition_status']) + [
            'is_active' => (bool) $row->is_active, 'available' => (bool) $row->is_active && (bool) $row->book_active
                && $row->condition_status === 'good' && $row->loan_id === null,
        ];
    }

    private function policyRow(object $row): array
    {
        return ['version' => (int) $row->version, 'loan_days' => (int) $row->loan_days,
            'daily_fine_paisa' => (int) $row->daily_fine_paisa, 'fine_cap_paisa' => (int) $row->fine_cap_paisa,
            'student_open_limit' => $row->student_open_limit === null ? null : (int) $row->student_open_limit,
            'staff_open_limit' => $row->staff_open_limit === null ? null : (int) $row->staff_open_limit,
            'lost_charge_paisa' => $row->lost_charge_paisa === null ? null : (int) $row->lost_charge_paisa,
            'damaged_charge_paisa' => $row->damaged_charge_paisa === null ? null : (int) $row->damaged_charge_paisa];
    }

    private function loanRow(object $row, string $today, bool $notes = true): array
    {
        $incident = $row->incident_status ?? null;
        $charge = $row->assessed_charge_paisa ?? null;

        return Data::fields($row, ['id', 'copy_id', 'copy_accession', 'book_title', 'borrower_name', 'borrower_reference', 'issued_on', 'due_on']) + [
            'borrower_kind' => $row->student_id ? 'student' : 'staff',
            'status' => $incident ?? ($row->returned_on !== null ? 'returned' : ($today > $row->due_on ? 'overdue' : 'open')),
            'returned_on' => $incident === 'lost' ? null : $row->returned_on,
            'closed_on' => $row->returned_on,
            'incident_reason' => $notes ? ($row->incident_reason ?? null) : null,
            'assessed_incident_paisa' => $charge === null ? null : (int) $charge,
            'restored_on' => $row->restored_on ?? null,
            'restoration_reason' => $notes ? ($row->restoration_reason ?? null) : null,
            'late_days' => $row->late_days === null ? $this->lateDays($row->due_on, $today) : (int) $row->late_days,
            'assessed_fine_paisa' => $row->assessed_fine_paisa === null ? null : (int) $row->assessed_fine_paisa,
        ];
    }
}
