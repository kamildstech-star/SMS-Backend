<?php

namespace App\Domain\Payments;

use App\Domain\Access\AccessAdministration;
use App\Domain\Fees\FeeLedgerIntegrity;
use App\Domain\Portal\PortalAccess;
use App\Domain\Students\StudentData as Data;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class StripeTestPayments
{
    private const ATTEMPTS = 'stripe_test_attempts';

    private const EVENTS = 'stripe_test_events';

    private const OUTCOMES = 'stripe_test_fee_outcomes';

    private const PERMISSION = 'stripe.testing.view';

    private const MAX_PAISA = 99_999_999;

    public function __construct(
        private readonly AccessAdministration $access,
        private readonly StripeSandbox $stripe,
    ) {}

    public function available(int $schoolId): bool
    {
        return $this->configuredSchool() === $schoolId && $schoolId > 0 && $this->stripe->enabled();
    }

    public function history(User $actor, int $student): array
    {
        $this->requireParent($actor, $student);
        $school = (int) $actor->school_id;
        if (! $this->available($school)) {
            return ['enabled' => false, 'attempts' => [], 'eligible_invoices' => []];
        }
        $attempts = $this->rows($school)->where('a.student_id', $student)->where('a.user_id', $actor->id)
            ->orderByDesc('a.id')->limit(30)->get($this->fields());
        $invoices = Data::scoped('fee_invoices', $school)->where('student_id', $student)->where('currency', 'PKR')
            ->whereBetween('balance_paisa', [1, self::MAX_PAISA])
            ->whereNotExists(fn (Builder $q) => $q->from(self::OUTCOMES.' as outcome')
                ->whereColumn('outcome.school_id', 'fee_invoices.school_id')->whereColumn('outcome.invoice_id', 'fee_invoices.id')
                ->where('outcome.status', 'simulated'))
            ->orderByDesc('month')->orderByDesc('id')->limit(30)->get(['id', 'invoice_no', 'balance_paisa']);

        return [
            'enabled' => true,
            'attempts' => $attempts->map(fn (object $row) => $this->item($row, true))->all(),
            'eligible_invoices' => $invoices->map(fn (object $row) => [
                'id' => (int) $row->id, 'invoice_no' => $row->invoice_no, 'balance_paisa' => (int) $row->balance_paisa,
            ])->all(),
        ];
    }

    public function start(User $actor, int $student, int $invoiceId, array $input): array
    {
        $this->requireParent($actor, $student);
        abort_unless($this->available((int) $actor->school_id), 404, 'Stripe sandbox is disabled.');
        $data = Data::validate($input, ['request_key' => ['required', 'uuid']]);
        ['attempt' => $attempt, 'created' => $created] = $this->access->write($actor, function (School $school, User $current) use ($student, $invoiceId, $data): array {
            $this->requireParent($current, $student);
            abort_unless($this->available((int) $school->id), 404, 'Stripe sandbox is disabled.');
            $sid = (int) $school->id;
            $invoice = $this->invoice($sid, $student, $invoiceId);
            $fingerprint = StripeTestFeeSettlement::quoteFingerprint($school, $invoice);
            $prior = Data::scoped(self::ATTEMPTS, $sid)->where('user_id', $current->id)
                ->where('request_key', strtolower($data['request_key']))->first();
            if ($prior !== null) {
                abort_unless((int) $prior->invoice_id === $invoiceId, 409, 'This checkout key already belongs to another invoice.');
                $this->ensureCurrentAttempt($prior, $fingerprint);

                return ['attempt' => $prior, 'created' => false];
            }
            abort_if(StripeTestFeeSettlement::hasSimulatedReceipt($sid, $invoiceId), 409, 'This invoice already has a successful test receipt.');
            abort_unless($invoice->currency === 'PKR' && (int) $invoice->balance_paisa > 0
                && (int) $invoice->balance_paisa <= self::MAX_PAISA, 422, 'This invoice balance is not eligible for sandbox checkout.');
            $active = Data::scoped(self::ATTEMPTS, $sid)->where('active_invoice_id', $invoiceId)->first();
            if ($active !== null) {
                abort_unless((int) $active->user_id === (int) $current->id, 409, 'An existing sandbox attempt is awaiting verification.');
                $this->ensureCurrentAttempt($active, $fingerprint);

                return ['attempt' => $active, 'created' => false];
            }
            FeeLedgerIntegrity::assertInvoice($sid, $invoice);
            $id = Data::insert(self::ATTEMPTS, $sid, [
                'user_id' => $current->id, 'student_id' => $student, 'invoice_id' => $invoiceId, 'active_invoice_id' => $invoiceId,
                'reference' => (string) Str::uuid(), 'request_key' => strtolower($data['request_key']),
                'amount_paisa' => (int) $invoice->balance_paisa, 'currency' => 'PKR', 'invoice_fingerprint' => $fingerprint,
                'status' => 'creating', 'expires_at' => now()->addHour(),
            ]);
            Audit::record($sid, $current->id, 'stripe_test.checkout_reserved', self::ATTEMPTS, $id);

            return ['attempt' => Data::find(self::ATTEMPTS, $sid, $id), 'created' => true];
        });

        if ($attempt->status === 'creating') {
            // Do not hold a school/database lock across a network call. Stripe's durable request
            // key is the attempt UUID, not a browser-supplied key or a new value on each retry.
            $expiresAt = CarbonImmutable::parse($attempt->expires_at)->getTimestamp();
            abort_if($expiresAt < now()->addSeconds(1860)->getTimestamp(), 409,
                'The unfinished sandbox attempt needs finance review before starting again.');
            $return = rtrim((string) config('sms.frontend_url'), '/').'/family?'.http_build_query(['child' => $student, 'stripe_test' => 'return']);
            try {
                $session = $this->stripe->createCheckout($attempt->reference, (int) $attempt->amount_paisa, $return, $return, $expiresAt);
            } catch (RuntimeException|\InvalidArgumentException) {
                abort(503, 'Stripe sandbox did not confirm checkout. Retry with the same invoice.');
            }
            $this->access->write($actor, function (School $school, User $current) use ($student, $attempt, $session): void {
                $this->requireParent($current, $student);
                abort_unless($this->available((int) $school->id), 409, 'Stripe sandbox is disabled.');
                $id = (int) $attempt->id;
                $latest = Data::find(self::ATTEMPTS, (int) $school->id, $id);
                abort_if($latest->session_id !== null && $latest->session_id !== $session['session_id'], 409,
                    'This attempt is already bound to different checkout evidence.');
                if ($latest->status === 'creating') {
                    Data::update(self::ATTEMPTS, (int) $school->id, $id, [
                        'session_id' => $session['session_id'], 'encrypted_checkout_url' => Crypt::encryptString($session['url']), 'status' => 'open',
                    ]);
                }
            });
        }

        $row = $this->rows((int) $actor->school_id)->where('a.id', $attempt->id)->first($this->fields());
        abort_if($row === null, 404, 'Sandbox payment unavailable.');

        return ['item' => $this->item($row, true), 'created' => $created];
    }

    public function notification(string $body, string $signature): void
    {
        $schoolId = $this->configuredSchool();
        abort_unless($schoolId > 0 && $this->available($schoolId), 404, 'Stripe sandbox is disabled.');
        try {
            $event = $this->stripe->verifyWebhook($body, $signature);
        } catch (\InvalidArgumentException) {
            abort(400, 'Invalid Stripe sandbox notification.');
        }
        if ($event['session_id'] === null || Data::scoped(self::EVENTS, $schoolId)->where('event_id', $event['event_id'])->exists()) {
            return;
        }
        try {
            $session = $this->stripe->retrieveCheckout($event['session_id']);
        } catch (RuntimeException|\InvalidArgumentException) {
            abort(503, 'Stripe sandbox evidence could not be verified. Retry this notification.');
        }

        DB::transaction(function () use ($schoolId, $event, $session): void {
            $school = School::query()->whereKey($schoolId)->lockForUpdate()->firstOrFail();
            if (Data::scoped(self::EVENTS, $schoolId)->where('event_id', $event['event_id'])->exists()) {
                return;
            }
            $attempt = Data::scoped(self::ATTEMPTS, $schoolId)->where('reference', $session['reference'])->first();
            if ($attempt === null || ($attempt->session_id !== null && $attempt->session_id !== $session['session_id'])
                || $event['session_id'] !== $session['session_id']) {
                return;
            }
            Data::insert(self::EVENTS, $schoolId, ['attempt_id' => $attempt->id, 'event_id' => $event['event_id'], 'kind' => $event['type']]);
            if (in_array($attempt->status, ['simulated', 'unapplied'], true)) {
                return;
            }
            $next = ['session_id' => $session['session_id']];
            if ($session['payment_status'] === 'paid' && $session['status'] === 'complete') {
                abort_unless(is_int($session['amount_received_paisa'] ?? null) && is_string($session['payment_intent_id'] ?? null),
                    503, 'Verified Stripe sandbox capture details are not yet available.');
                $outcome = StripeTestFeeSettlement::apply($school, $attempt, $session['payment_intent_id'], $session['amount_received_paisa'], $session['currency']);
                $next += ['status' => $outcome['status'], 'active_invoice_id' => null, 'encrypted_checkout_url' => null];
            } elseif (! in_array($attempt->status, ['expired', 'failed'], true)) {
                if ($session['status'] === 'expired') {
                    $next += ['status' => 'expired', 'active_invoice_id' => null, 'encrypted_checkout_url' => null];
                } elseif ($event['type'] === 'checkout.session.async_payment_failed' && $session['payment_status'] === 'unpaid') {
                    $next += ['status' => 'failed', 'active_invoice_id' => null, 'encrypted_checkout_url' => null];
                } elseif ($session['status'] === 'complete') {
                    $next += ['status' => 'pending', 'encrypted_checkout_url' => null];
                }
            }
            Data::update(self::ATTEMPTS, $schoolId, (int) $attempt->id, $next);
        }, 3);
    }

    public function reconciliation(User $actor, array $input): array
    {
        abort_unless(! PortalAccess::hasFamilyRole($actor) && $actor->allows(self::PERMISSION), 403, 'Stripe sandbox reconciliation is restricted.');
        $school = (int) $actor->school_id;
        abort_unless($this->available($school), 404, 'Stripe sandbox is disabled.');
        $filter = Data::validate($input, [
            'page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'status' => ['sometimes', 'in:creating,open,pending,simulated,unapplied,expired,failed'],
        ]);

        return DB::transaction(function () use ($school, $filter): array {
            $scoped = $this->rows($school);
            $pending = (clone $scoped)->whereIn('a.status', ['creating', 'open', 'pending'])->count();
            $page = Data::page($scoped->when(isset($filter['status']), fn ($q) => $q->where('a.status', $filter['status']))
                ->orderByDesc('a.id')->select($this->fields()), $filter, fn (array $items) => array_map(fn ($a) => $this->item($a, false), $items));
            $outcomes = Data::scoped(self::OUTCOMES, $school);

            return $page + ['totals' => [
                'simulated_paisa' => (int) (clone $outcomes)->where('status', 'simulated')->sum('amount_paisa'),
                'unapplied_paisa' => (int) (clone $outcomes)->where('status', 'unapplied')->where('received_currency', 'PKR')->sum('received_minor'),
                'pending_count' => $pending,
            ]];
        });
    }

    private function configuredSchool(): int
    {
        $value = config('stripe_sandbox.school_id');

        return (is_int($value) || (is_string($value) && ctype_digit($value))) ? (int) $value : 0;
    }

    private function requireParent(User $actor, int $student): void
    {
        abort_unless(PortalAccess::kind($actor) === 'parent', 403, 'Use a verified parent account.');
        PortalAccess::student($actor, $student);
    }

    private function invoice(int $school, int $student, int $invoiceId): object
    {
        $invoice = Data::scoped('fee_invoices', $school)->where('student_id', $student)->where('id', $invoiceId)->first();
        abort_if($invoice === null, 404, 'Invoice unavailable.');

        return $invoice;
    }

    private function ensureCurrentAttempt(object $attempt, string $fingerprint): void
    {
        if (in_array($attempt->status, ['creating', 'open', 'pending'], true)) {
            abort_unless(hash_equals($attempt->invoice_fingerprint, $fingerprint), 409,
                'The invoice changed. Existing sandbox payment evidence must be reconciled before another checkout.');
        }
    }

    private function rows(int $school): Builder
    {
        return DB::table(self::ATTEMPTS.' as a')->where('a.school_id', $school)
            ->join('fee_invoices as invoice', fn ($join) => $join->on('invoice.school_id', '=', 'a.school_id')
                ->on('invoice.id', '=', 'a.invoice_id')->on('invoice.student_id', '=', 'a.student_id'));
    }

    private function fields(): array
    {
        return ['a.*', 'invoice.invoice_no'];
    }

    private function item(object $attempt, bool $parent): array
    {
        $id = (int) $attempt->id;
        $url = null;
        if ($parent && $attempt->status === 'open' && $attempt->encrypted_checkout_url !== null
            && CarbonImmutable::parse($attempt->expires_at)->isFuture()) {
            $school = School::query()->find((int) $attempt->school_id);
            $invoice = $this->invoice((int) $attempt->school_id, (int) $attempt->student_id, (int) $attempt->invoice_id);
            if ($school !== null && hash_equals($attempt->invoice_fingerprint, StripeTestFeeSettlement::quoteFingerprint($school, $invoice))) {
                $url = Crypt::decryptString($attempt->encrypted_checkout_url);
            }
        }

        return [
            'id' => $id, 'invoice_id' => (int) $attempt->invoice_id, 'invoice_no' => $attempt->invoice_no,
            'student_id' => (int) $attempt->student_id, 'amount_paisa' => (int) $attempt->amount_paisa, 'currency' => 'PKR',
            'status' => $attempt->status, 'created_at' => $attempt->created_at, 'checkout_url' => $url,
            'outcome' => StripeTestFeeSettlement::outcomeFor((int) $attempt->school_id, $id),
        ];
    }
}
