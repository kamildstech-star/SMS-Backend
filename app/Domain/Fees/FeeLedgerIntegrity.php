<?php

namespace App\Domain\Fees;

use App\Domain\Students\StudentData;
use Illuminate\Support\Facades\DB;

final class FeeLedgerIntegrity
{
    /** Reconcile one invoice's independently aggregated facts while holding the school write lock. */
    public static function assertInvoice(int $school, object $invoice): void
    {
        $id = (int) $invoice->id;
        $items = StudentData::scoped('fee_invoice_items', $school)->where('invoice_id', $id)
            ->selectRaw('COUNT(*) as line_count, SUM(CASE WHEN amount_paisa >= 0 THEN amount_paisa ELSE 0 END) as base, SUM(CASE WHEN amount_paisa < 0 THEN -amount_paisa ELSE 0 END) as discount')
            ->first();
        $changes = StudentData::scoped('fee_adjustments', $school)->where('invoice_id', $id)
            ->selectRaw("COALESCE(SUM(amount_paisa), 0) as adjusted, SUM(CASE WHEN kind = 'late' THEN 1 ELSE 0 END) as late_count, SUM(CASE WHEN kind = 'late' THEN amount_paisa ELSE 0 END) as late")
            ->first();
        $adjusted = (int) $changes->adjusted;
        $lateApplied = (bool) $invoice->late_applied;
        $allocated = (int) StudentData::scoped('fee_payment_allocations', $school)->where('invoice_id', $id)->sum('amount_paisa');
        $reversed = (int) DB::table('fee_allocation_reversals as reversal')
            ->join('fee_payment_allocations as allocation', function ($join): void {
                $join->on('allocation.school_id', '=', 'reversal.school_id')
                    ->on('allocation.payment_id', '=', 'reversal.payment_id')
                    ->on('allocation.id', '=', 'reversal.allocation_id');
            })
            ->where('reversal.school_id', $school)->where('allocation.invoice_id', $id)->sum('reversal.amount_paisa');

        $base = (int) $items->base;
        $discount = (int) $items->discount;
        $issued = $base - $discount;
        $paid = $allocated - $reversed;
        $payable = $issued + $adjusted;
        abort_unless($invoice->currency === 'PKR' && (int) $items->line_count > 0
            && $base === (int) $invoice->base_paisa
            && $discount === (int) $invoice->discount_paisa
            && $issued >= 0 && $issued === (int) $invoice->issued_paisa
            && $adjusted === (int) $invoice->adjustments_paisa
            && (int) $changes->late_count === ($lateApplied ? 1 : 0)
            && (int) $changes->late === ($lateApplied ? (int) $invoice->late_fee_paisa : 0)
            && $reversed >= 0 && $paid >= 0 && $paid === (int) $invoice->net_paid_paisa
            && $payable >= $paid && $payable <= FeeAccess::MAX_PAISA
            && $payable - $paid === (int) $invoice->balance_paisa,
            409, 'The invoice ledger requires reconciliation before it can accept financial changes.');
    }
}
