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
            'per_page' => ['integer', 'between:1,100'], 'status' => ['in:open,overdue,returned,active,available'],
            'kind' => ['in:student,staff']]);
        $status = $filter['status'] ?? null;
        if ($status !== null) {
            $allowed = match ($kind) {
                'books' => ['active'],
                'copies' => ['available'],
                'loans' => ['open', 'overdue', 'returned'],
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
                $query->whereNull('l.id')->where('c.is_active', true)->where('b.is_active', true);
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
        $query = Data::scoped(self::LOANS, $sid);
        Data::search($query, ['copy_accession', 'book_title', 'borrower_name', 'borrower_reference'], $search);
        if ($status === 'returned') {
            $query->whereNotNull('returned_on');
        } elseif (in_array($status, ['open', 'overdue'], true)) {
            $query->whereNull('returned_on');
            if ($status === 'overdue') {
                $query->where('due_on', '<', $today);
            }
        }

        return Data::page($query->orderByDesc('id'), $filter, fn ($rows) => array_map(fn ($row) => $this->loanRow($row, $today), $rows));
    }

    public function book(User $actor, array $input, ?int $id = null): array
    {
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
        $d = Data::validate($input, [
            'loan_days' => ['required', 'integer', 'between:1,365'],
            'daily_fine_paisa' => ['required', 'integer', 'between:0,1000000'],
            'fine_cap_paisa' => ['required', 'integer', 'between:0,100000000'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ]);
        foreach (['daily_fine_paisa', 'fine_cap_paisa'] as $amount) {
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
        $d = Data::validate($input, ['copy_id' => ['required', 'integer', 'min:1'], 'borrower_kind' => ['required', 'in:student,staff'],
            'borrower_id' => ['required', 'integer', 'min:1'], 'client_key' => ['required', 'uuid']]);

        return $this->write($actor, function (School $school, User $current) use ($d): array {
            $sid = (int) $school->id;
            $today = Data::today($school);
            $emp = $d['borrower_kind'] === 'staff';
            $borrowerCol = $emp ? 'staff_id' : 'student_id';
            $key = strtolower($d['client_key']);
            $replay = Data::scoped(self::LOANS, $sid)->where('client_key', $key)->first();
            if ($replay) {
                abort_unless((int) $replay->issued_by === (int) $current->id && (int) $replay->$borrowerCol === (int) $d['borrower_id']
                    && (int) $replay->copy_id === (int) $d['copy_id'], 409, 'The checkout request key already belongs to a different issue.');

                return ['data' => $this->loanRow($replay, $today), 'created' => false];
            }
            $copy = $this->copies($sid)->where('c.id', $d['copy_id'])->first();
            abort_if($copy === null, 404, 'Copy not found.');
            abort_unless($copy->is_active && $copy->book_active && $copy->loan_id === null, 409, 'Copy is not available.');
            $borrower = Data::scoped($emp ? 'staff' : 'students', $sid)->where('id', $d['borrower_id']);
            $this->activeBorrowers($borrower, $emp);
            $borrower = $borrower->first();
            abort_if($borrower === null, 404, 'Active borrower not found.');
            $policy = $this->policy($sid);
            abort_if($policy === null, 409, 'Configure a library borrowing policy first.');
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

    public function finish(User $actor, int $id): array
    {
        return $this->write($actor, function (School $school, User $current) use ($id): array {
            $sid = (int) $school->id;
            $loan = Data::find(self::LOANS, $sid, $id);
            $today = Data::today($school);
            if ($loan->returned_on === null) {
                abort_if($today < $loan->issued_on, 409, 'School date is before the original checkout date.');
                $policy = Data::find(self::POLICIES, $sid, (int) $loan->policy_id);
                $late = $this->lateDays($loan->due_on, $today);
                $fine = min($late * (int) $policy->daily_fine_paisa, (int) $policy->fine_cap_paisa);
                Data::update(self::LOANS, $sid, $id, ['returned_on' => $today, 'late_days' => $late, 'assessed_fine_paisa' => $fine, 'returned_by' => $current->id]);
                Audit::record($sid, $current->id, 'library.loan.returned', self::LOANS, $id, ['late_days' => $late, 'assessed_fine_paisa' => $fine]);
                $loan = Data::find(self::LOANS, $sid, $id);
            }

            return $this->loanRow($loan, $today);
        });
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
        return Data::fields($row, ['id', 'book_id', 'book_title', 'accession', 'shelf', 'loan_id', 'version']) + [
            'is_active' => (bool) $row->is_active, 'available' => (bool) $row->is_active && (bool) $row->book_active && $row->loan_id === null,
        ];
    }

    private function policyRow(object $row): array
    {
        return ['version' => (int) $row->version, 'loan_days' => (int) $row->loan_days,
            'daily_fine_paisa' => (int) $row->daily_fine_paisa, 'fine_cap_paisa' => (int) $row->fine_cap_paisa];
    }

    private function loanRow(object $row, string $today): array
    {
        return Data::fields($row, ['id', 'copy_id', 'copy_accession', 'book_title', 'borrower_name', 'borrower_reference', 'issued_on', 'due_on', 'returned_on']) + [
            'borrower_kind' => $row->student_id ? 'student' : 'staff',
            'status' => $row->returned_on !== null ? 'returned' : ($today > $row->due_on ? 'overdue' : 'open'),
            'late_days' => $row->late_days === null ? $this->lateDays($row->due_on, $today) : (int) $row->late_days,
            'assessed_fine_paisa' => $row->assessed_fine_paisa === null ? null : (int) $row->assessed_fine_paisa,
        ];
    }
}
