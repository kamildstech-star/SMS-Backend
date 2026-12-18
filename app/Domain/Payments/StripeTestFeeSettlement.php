<?php

namespace App\Domain\Payments;

use App\Domain\Fees\FeeLedgerIntegrity;
use App\Domain\Portal\PortalAccess;
use App\Domain\Students\StudentData;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StripeTestFeeSettlement
{
    private const TABLE = 'stripe_test_fee_outcomes';

    /**
     * Fingerprint the exact canonical facts, including append-only high-water IDs. A manual
     * collection (even one subsequently reversed), charge or correction invalidates the quote.
     * Call while holding the same school lock as canonical fee writes.
     */
    public static function quoteFingerprint(School $school, object $invoice): string
    {
        $scope = (int) $school->id;
        abort_unless((int) $invoice->school_id === $scope, 404);
        $invoiceId = (int) $invoice->id;
        $adjustment = StudentData::scoped('fee_adjustments', $scope)->where('invoice_id', $invoiceId)->max('id');
        $allocation = StudentData::scoped('fee_payment_allocations', $scope)->where('invoice_id', $invoiceId)->max('id');
        $reversal = DB::table('fee_allocation_reversals as reversal')
            ->join('fee_payment_allocations as allocation', fn (JoinClause $j) => $j
                ->on('reversal.school_id', '=', 'allocation.school_id')->on('reversal.payment_id', '=', 'allocation.payment_id')
                ->on('reversal.allocation_id', '=', 'allocation.id'))
            ->where('reversal.school_id', $scope)->where('allocation.invoice_id', $invoiceId)->max('reversal.id');

        return hash('sha256', json_encode([$scope, $invoiceId, (int) $invoice->student_id, $invoice->currency,
            (int) $invoice->base_paisa, (int) $invoice->discount_paisa, (int) $invoice->issued_paisa,
            (int) $invoice->net_paid_paisa, (int) $invoice->balance_paisa, (int) $invoice->adjustments_paisa,
            (int) $invoice->late_fee_paisa, (bool) $invoice->late_applied, (int) $adjustment, (int) $allocation, (int) $reversal],
            JSON_THROW_ON_ERROR));
    }

    public static function hasSimulatedReceipt(int $schoolId, int $invoiceId): bool
    {
        return StudentData::scoped(self::TABLE, $schoolId)->where('simulated_invoice_claim', $invoiceId)->exists();
    }

    public static function outcomeFor(int $schoolId, int $attemptId): ?array
    {
        $row = StudentData::scoped(self::TABLE, $schoolId)->where('attempt_id', $attemptId)->first();

        return $row === null ? null : self::project($row);
    }

    /**
     * The caller verifies test-mode Stripe results and holds the school write lock. This
     * method never calls a provider and never posts to the canonical invoice, cash drawers,
     * allocations, receipts, reversals or fee reporting. Exceptions are immutable evidence.
     */
    public static function apply(School $school, object $attempt, string $intentId, int $amount, string $currency): array
    {
        $scope = (int) $school->id;
        $configured = (string) config('stripe_sandbox.school_id');
        abort_unless(app()->environment('local', 'testing') && config('stripe_sandbox.enabled') === true
            && ctype_digit($configured) && $scope === (int) $configured, 403, 'Stripe test settlement is disabled for this school.');
        abort_unless(DB::transactionLevel() > 0, 409, 'Stripe test settlement must run within the verified school transaction.');
        abort_unless((int) $attempt->school_id === $scope, 404);
        $intentId = trim($intentId);
        $currency = strtoupper($currency);
        abort_unless(preg_match('/\Api_[A-Za-z0-9_]{1,97}\z/D', $intentId) === 1
            && preg_match('/\A[A-Z]{3}\z/D', $currency) === 1 && $amount > 0, 409, 'Stripe test settlement facts are malformed.');

        $attempt = StudentData::scoped('stripe_test_attempts', $scope)->where('id', (int) $attempt->id)->lockForUpdate()->first();
        abort_unless($attempt !== null, 404);
        $prior = StudentData::scoped(self::TABLE, $scope)->where('attempt_id', $attempt->id)->first();
        if ($prior !== null) {
            abort_unless(hash_equals($prior->intent_id, $intentId) && (int) $prior->received_minor === $amount
                && $prior->received_currency === $currency, 409, 'This attempt already has different immutable settlement evidence.');

            return self::project($prior);
        }
        abort_if(DB::table(self::TABLE)->where('intent_id', $intentId)->exists(), 409,
            'This provider settlement was already linked to a different attempt.');

        $invoice = StudentData::scoped('fee_invoices', $scope)->where('id', $attempt->invoice_id)
            ->where('student_id', $attempt->student_id)->lockForUpdate()->first();
        abort_unless($invoice !== null, 404);
        $reason = match (true) {
            $currency !== 'PKR' || $attempt->currency !== 'PKR' || $invoice->currency !== 'PKR' => 'currency_mismatch',
            $amount !== (int) $attempt->amount_paisa => 'amount_mismatch',
            ! self::canApplyToChild($school, $attempt) => 'access_changed',
            self::hasSimulatedReceipt($scope, (int) $invoice->id) => 'already_simulated',
            default => self::invoiceException($school, $invoice, $attempt, $amount),
        };
        $simulated = $reason === null;
        $id = DB::table(self::TABLE)->insertGetId([
            'school_id' => $scope, 'attempt_id' => $attempt->id, 'student_id' => $attempt->student_id,
            'invoice_id' => $attempt->invoice_id, 'intent_id' => $intentId, 'received_minor' => $amount,
            'received_currency' => $currency, 'amount_paisa' => $attempt->amount_paisa, 'currency' => 'PKR',
            'status' => $simulated ? 'simulated' : 'unapplied', 'reason' => $reason,
            'receipt_no' => $simulated ? 'TST-'.strtoupper($attempt->reference) : null,
            'created_at' => now(),
        ]);

        return self::project(StudentData::find(self::TABLE, $scope, $id));
    }

    private static function canApplyToChild(School $school, object $attempt): bool
    {
        $user = $school->users()->whereKey((int) $attempt->user_id)->first();
        if ($user === null) {
            return false;
        }
        try {
            PortalAccess::student($user, (int) $attempt->student_id);

            return true;
        } catch (HttpExceptionInterface $e) {
            if (in_array($e->getStatusCode(), [403, 404], true)) {
                return false;
            }
            throw $e;
        }
    }

    private static function invoiceException(School $school, object $invoice, object $attempt, int $amount): ?string
    {
        try {
            FeeLedgerIntegrity::assertInvoice((int) $school->id, $invoice);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 409) {
                return 'ledger_requires_review';
            }
            throw $e;
        }

        return (int) $invoice->balance_paisa === $amount
            && hash_equals((string) $attempt->invoice_fingerprint, self::quoteFingerprint($school, $invoice))
            ? null : 'invoice_changed';
    }

    private static function project(object $row): array
    {
        return [
            'attempt_id' => (int) $row->attempt_id, 'status' => $row->status, 'reason' => $row->reason,
            'method' => 'stripe_test', 'receipt_no' => $row->receipt_no, 'amount_paisa' => (int) $row->amount_paisa,
            'currency' => $row->currency, 'simulated_balance_paisa' => $row->status === 'simulated' ? 0 : null,
            'recorded_at' => CarbonImmutable::parse($row->created_at, config('app.timezone'))->utc()->toISOString(),
        ];
    }
}
