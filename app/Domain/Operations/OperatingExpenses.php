<?php

namespace App\Domain\Operations;

use App\Domain\Access\AccessAdministration;
use App\Domain\Fees\FeeBillingData;
use App\Domain\Payroll\PayrollLedger;
use App\Domain\Students\StudentData as Data;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final class OperatingExpenses
{
    private const CATEGORIES = 'ops_expense_categories';

    private const ENTRIES = 'ops_expense_entries';

    private const VENDORS = 'inventory_vendors';

    private const METHODS = ['cash', 'bank_transfer', 'cheque', 'card'];

    private const CATEGORY_FIELDS = ['id', 'code', 'name', 'version', 'is_active'];

    private const ENTRY_FIELDS = ['id', 'category_id', 'category_name', 'original_id', 'kind', 'effective_on', 'amount_paisa',
        'description', 'reference', 'payment_method', 'vendor_id', 'vendor_code', 'vendor_name', 'status', 'review_reason', 'created_by', 'reviewed_by', 'reviewed_at'];

    public function __construct(private readonly AccessAdministration $writes) {}

    public function categories(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES);
        $f = Data::validate($input, OperationsAccess::filters() + ['status' => ['sometimes', 'in:active,inactive']]);
        $q = Data::scoped(self::CATEGORIES, (int) $actor->school_id)->orderBy('name')->orderBy('id');
        if (isset($f['status'])) {
            $q->where('is_active', $f['status'] === 'active');
        }

        return Data::page($q, $f, fn ($rows) => array_map(self::category(...), $rows));
    }

    public function vendors(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES, OperationsAccess::RECORD);
        $f = Data::validate($input, OperationsAccess::filters() + ['q' => ['sometimes', 'string', 'min:2', 'max:120']]);
        $q = Data::scoped(self::VENDORS, (int) $actor->school_id)->where('is_active', true)
            ->select(['id', 'code', 'name'])->orderBy('name')->orderBy('id');
        Data::search($q, ['code', 'name'], $f['q'] ?? null);

        return Data::page($q, $f, fn ($rows) => array_map(fn ($row) => Data::fields($row, ['id', 'code', 'name']), $rows));
    }

    public function saveCategory(User $actor, ?int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES, OperationsAccess::RECORD);
        $rules = ['code' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,31}\z/D'], 'name' => ['required', 'string', 'max:120']];
        $rules = $id === null ? $rules : ['expected_version' => OperationsAccess::version(), 'is_active' => ['required', 'boolean']];
        $data = Data::validate($input, $rules);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $data): array {
            OperationsAccess::require($current, OperationsAccess::EXPENSES, OperationsAccess::RECORD);
            if ($id === null) {
                $code = strtoupper($data['code']);
                abort_if(Data::scoped(self::CATEGORIES, $school->id)->where('code', $code)->exists(), 409, 'This expense category code already exists.');
                $saved = Data::insert(self::CATEGORIES, $school->id, ['code' => $code, 'name' => $data['name']]);
            } else {
                $row = Data::find(self::CATEGORIES, $school->id, $id);
                abort_unless($row->version === $data['expected_version'], 409, 'Reload this expense category before updating it.');
                Data::update(self::CATEGORIES, $school->id, $id, ['is_active' => (bool) $data['is_active'], 'version' => $row->version + 1]);
                $saved = $id;
            }
            Audit::record($school->id, $current->id, 'operations.expense_category_changed', self::CATEGORIES, $saved);

            return self::category(Data::find(self::CATEGORIES, $school->id, $saved));
        });
    }

    public function entries(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES);
        $f = Data::validate($input, OperationsAccess::filters() + ['month' => self::month(false),
            'status' => ['sometimes', 'in:pending,posted,rejected'], 'category_id' => ['sometimes', ...Data::id()],
            'payment_method' => ['sometimes', 'in:legacy_unknown,'.implode(',', self::METHODS)]]);
        $q = self::query((int) $actor->school_id)->select(self::ENTRIES.'.*', self::CATEGORIES.'.name as category_name')
            ->orderByDesc(self::ENTRIES.'.effective_on')->orderByDesc(self::ENTRIES.'.id');
        if (isset($f['month'])) {
            self::period($q, $f['month']);
        }
        foreach (['status', 'category_id'] as $field) {
            if (isset($f[$field])) {
                $q->where(self::ENTRIES.'.'.$field, $f[$field]);
            }
        }

        if (isset($f['payment_method'])) {
            $f['payment_method'] === 'legacy_unknown' ? $q->whereNull(self::ENTRIES.'.payment_method')
                : $q->where(self::ENTRIES.'.payment_method', $f['payment_method']);
        }

        return Data::page($q, $f, fn ($rows) => array_map(self::entry(...), $rows));
    }

    public function submit(User $actor, ?int $original, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES, OperationsAccess::RECORD);
        $rules = ['effective_on' => Data::date(), 'description' => ['required', 'string', 'max:240'],
            'reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]{0,71}\z/D'], 'client_key' => ['required', 'uuid']];
        $d = Data::validate($input, $rules + ($original === null ? [
            'category_id' => Data::id(), 'amount_paisa' => ['required'],
            'payment_method' => ['sometimes', 'required', 'in:'.implode(',', self::METHODS)],
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ] : []));
        $d['reference'] = strtoupper($d['reference']);
        $d['client_key'] = strtolower($d['client_key']);
        if ($original === null) {
            Data::require(is_int($d['amount_paisa']) && $d['amount_paisa'] >= 1 && $d['amount_paisa'] <= 9_000_000_000,
                'amount_paisa', 'Enter an integer amount in paisa between 1 and 9,000,000,000.');
        }
        ksort($d);
        $fingerprint = hash('sha256', json_encode([$original, $d], JSON_THROW_ON_ERROR));

        return $this->writes->write($actor, function (School $school, User $current) use ($original, $d, $fingerprint): array {
            OperationsAccess::require($current, OperationsAccess::EXPENSES, OperationsAccess::RECORD);
            $existing = Data::scoped(self::ENTRIES, $school->id)->where('client_key', $d['client_key'])->first();
            if ($existing !== null) {
                abort_unless($existing->created_by === $current->id && hash_equals($existing->request_hash, $fingerprint), 409, 'This request key is already in use.');

                return ['row' => self::fetch($school->id, $existing->id), 'created' => false];
            }
            if ($original === null) {
                Data::require(isset($d['payment_method']), 'payment_method', 'Choose the actual method used for this operating expense.');
                FeeBillingData::requirePKR($school);
            }
            Data::require($d['effective_on'] <= Data::today($school), 'effective_on', 'Enter the actual date, no later than today.');
            self::requireReference($school->id, $d['reference']);
            if ($original !== null) {
                $source = Data::find(self::ENTRIES, $school->id, $original);
                abort_unless($source->kind === 'expense' && $source->status === 'posted', 409, 'Only an original posted operating expense can be reversed.');
                Data::require($d['effective_on'] >= $source->effective_on, 'effective_on', 'A reversal cannot predate its original expense.');
                abort_if(Data::scoped(self::ENTRIES, $school->id)->where('reversal_claim', $original)->exists(), 409, 'A pending or posted reversal already exists.');
                $values = ['category_id' => $source->category_id, 'amount_paisa' => $source->amount_paisa,
                    'payment_method' => $source->payment_method, 'vendor_id' => $source->vendor_id,
                    'vendor_code' => $source->vendor_code, 'vendor_name' => $source->vendor_name];
            } else {
                $category = Data::find(self::CATEGORIES, $school->id, $d['category_id']);
                abort_unless($category->is_active, 409, 'Choose an active expense category.');
                $vendor = isset($d['vendor_id']) ? Data::find(self::VENDORS, $school->id, $d['vendor_id']) : null;
                abort_if($vendor !== null && ! $vendor->is_active, 409, 'Choose an active vendor or leave the optional vendor blank.');
                $values = ['category_id' => $d['category_id'], 'amount_paisa' => $d['amount_paisa'],
                    'vendor_code' => $vendor?->code, 'vendor_name' => $vendor?->name];
            }
            $id = Data::insert(self::ENTRIES, $school->id, $values + $d + [
                'kind' => $original === null ? 'expense' : 'reversal', 'original_id' => $original, 'reversal_claim' => $original,
                'reference_claim' => $d['reference'], 'request_hash' => $fingerprint, 'created_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'operations.expense_submitted', self::ENTRIES, $id, ['original_id' => $original]);

            return ['row' => self::fetch($school->id, $id), 'created' => true];
        });
    }

    public function decide(User $actor, int $id, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES, OperationsAccess::APPROVE);
        $d = Data::validate($input, ['decision' => ['required', 'in:approve,reject'], 'reason' => ['required', 'string', 'max:300']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d): array {
            OperationsAccess::require($current, OperationsAccess::EXPENSES, OperationsAccess::APPROVE);
            $row = Data::find(self::ENTRIES, $school->id, $id);
            abort_if($row->created_by === $current->id, 403, 'A different authorized person must review this entry.');
            $status = $d['decision'] === 'approve' ? 'posted' : 'rejected';
            if ($row->status !== 'pending') {
                abort_unless($row->reviewed_by === $current->id && $row->status === $status && $row->review_reason === $d['reason'],
                    409, 'This entry has already been reviewed.');

                return self::fetch($school->id, $id);
            }
            if ($status === 'posted') {
                abort_if(PayrollLedger::externalReferenceUsed($school->id, $row->reference), 409, 'This reference already belongs to payroll.');
            }
            $decision = ['status' => $status, 'reviewed_by' => $current->id, 'review_reason' => $d['reason'], 'reviewed_at' => now()];
            if ($status === 'rejected') {
                $decision += ['reference_claim' => null, 'reversal_claim' => null];
            }
            Data::update(self::ENTRIES, $school->id, $id, $decision);
            Audit::record($school->id, $current->id, 'operations.expense_'.$status, self::ENTRIES, $id);

            return self::fetch($school->id, $id);
        });
    }

    public function report(User $actor, array $input): array
    {
        OperationsAccess::require($actor, OperationsAccess::EXPENSES);
        $f = Data::validate($input, ['month' => self::month(true)]);
        $q = self::query((int) $actor->school_id)->where(self::ENTRIES.'.status', 'posted');
        self::period($q, $f['month']);
        $segments = $q->groupBy(self::CATEGORIES.'.id', self::CATEGORIES.'.name', self::ENTRIES.'.payment_method')
            ->orderBy(self::CATEGORIES.'.name')->orderBy(self::CATEGORIES.'.id')
            ->select(self::CATEGORIES.'.id as category_id', self::CATEGORIES.'.name as category_name', self::ENTRIES.'.payment_method')
            ->selectRaw("SUM(CASE WHEN ops_expense_entries.kind = 'expense' THEN ops_expense_entries.amount_paisa ELSE 0 END) AS expenses_paisa")
            ->selectRaw("SUM(CASE WHEN ops_expense_entries.kind = 'reversal' THEN ops_expense_entries.amount_paisa ELSE 0 END) AS reversals_paisa")
            ->get()->map(fn ($row) => [
                'category_id' => (int) $row->category_id, 'category_name' => $row->category_name, 'payment_method' => $row->payment_method,
                'expenses_paisa' => (int) $row->expenses_paisa, 'reversals_paisa' => (int) $row->reversals_paisa,
                'net_paisa' => (int) $row->expenses_paisa - (int) $row->reversals_paisa,
            ]);

        $totals = fn ($rows): array => ['expenses_paisa' => $rows->sum('expenses_paisa'),
            'reversals_paisa' => $rows->sum('reversals_paisa'), 'net_paisa' => $rows->sum('net_paisa')];
        $categories = $segments->groupBy('category_id')->map(fn ($rows): array => [
            'category_id' => $rows->first()['category_id'], 'category_name' => $rows->first()['category_name'],
        ] + $totals($rows))->values()->all();
        $methods = $segments->groupBy(fn (array $row) => $row['payment_method'] ?? 'legacy_unknown')
            ->sortKeys()->map(fn ($rows): array => ['payment_method' => $rows->first()['payment_method']] + $totals($rows))->values()->all();

        return ['month' => $f['month'], 'currency' => 'PKR', 'scope' => 'non_payroll_operating_expenses',
            'categories' => $categories, 'payment_methods' => $methods] + $totals($segments);
    }

    public static function externalReferenceUsed(int $school, string $ref): bool
    {
        return Data::scoped(self::ENTRIES, $school)->where('reference_claim', strtoupper(trim($ref)))->exists();
    }

    private static function requireReference(int $school, string $ref): void
    {
        abort_if(self::externalReferenceUsed($school, $ref), 409, 'This operating proof reference is already in use.');
        abort_if(PayrollLedger::externalReferenceUsed($school, $ref), 409, 'This reference already belongs to payroll.');
    }

    private static function month(bool $required): array
    {
        return [$required ? 'required' : 'sometimes', 'regex:/\A(?:19[0-9]{2}|[2-9][0-9]{3})-(?:0[1-9]|1[0-2])\z/D'];
    }

    private static function period(Builder $q, string $month): void
    {
        $start = $month.'-01';
        $q->where(self::ENTRIES.'.effective_on', '>=', $start)->where(self::ENTRIES.'.effective_on', '<', CarbonImmutable::parse($start)->addMonth()->toDateString());
    }

    private static function query(int $school): Builder
    {
        return Data::scoped(self::ENTRIES, $school)->join(self::CATEGORIES, fn ($join) => $join
            ->on(self::CATEGORIES.'.school_id', '=', self::ENTRIES.'.school_id')->on(self::CATEGORIES.'.id', '=', self::ENTRIES.'.category_id'));
    }

    private static function fetch(int $school, int $id): array
    {
        return self::entry(self::query($school)->where(self::ENTRIES.'.id', $id)->first([self::ENTRIES.'.*', self::CATEGORIES.'.name as category_name']));
    }

    private static function category(object $row): array
    {
        return ['is_active' => (bool) $row->is_active] + Data::fields($row, self::CATEGORY_FIELDS);
    }

    private static function entry(object $row): array
    {
        return ['amount_paisa' => (int) $row->amount_paisa] + Data::fields($row, self::ENTRY_FIELDS);
    }
}
