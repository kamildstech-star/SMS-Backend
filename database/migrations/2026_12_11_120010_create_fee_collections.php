<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashier_shifts', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'cashier_id', 'users', 'shift_cashier_fk');
            $t->date('business_date');
            $t->unsignedBigInteger('opening_paisa');
            $t->string('status', 10)->default('open');
            $t->unsignedTinyInteger('open_marker')->nullable()->storedAs("case when status = 'open' then 1 else null end");
            $t->unique(['school_id', 'cashier_id', 'open_marker'], 'shift_cashier_single_open');
            $t->index(['school_id', 'business_date', 'id'], 'shift_by_business_day');
        });

        Schema::create('cashier_reconciliations', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'shift_id', 'cashier_shifts', 'reconcile_shift_fk');
            $this->ref($t, 'created_by', 'users', 'reconcile_actor_fk');
            $t->unsignedBigInteger('cash_collected_paisa');
            $t->unsignedBigInteger('cash_corrected_paisa');
            $t->unsignedBigInteger('cash_refunded_paisa');
            $t->unsignedBigInteger('expected_paisa');
            $t->unsignedBigInteger('counted_paisa');
            $t->bigInteger('variance_paisa');
            $t->text('reason')->nullable();
            $t->unique(['school_id', 'shift_id'], 'reconcile_shift_once');
        });

        Schema::create('fee_payments', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'student_id', 'students', 'payment_student_fk');
            $this->ref($t, 'shift_id', 'cashier_shifts', 'payment_shift_fk', true);
            $this->ref($t, 'created_by', 'users', 'payment_actor_fk');
            $t->unsignedBigInteger('amount_paisa');
            $t->string('currency', 3)->default('PKR');
            $t->string('method', 8);
            $t->string('bank_channel', 50)->nullable();
            $t->string('bank_reference', 80)->nullable();
            $t->date('business_date');
            $this->idempotency($t, 'payment_client_once');
            $t->unique(['school_id', 'bank_channel', 'bank_reference'], 'payment_bank_confirmation_once');
            $t->unique(['school_id', 'student_id', 'id'], 'payment_student_scope');
            $t->index(['school_id', 'business_date', 'method'], 'payment_by_day_method');
        });

        Schema::create('fee_payment_allocations', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('invoice_id');
            $t->foreign(['school_id', 'student_id', 'payment_id'], 'allocation_payment_scope')
                ->references(['school_id', 'student_id', 'id'])->on('fee_payments')->restrictOnDelete();
            $t->foreign(['school_id', 'student_id', 'invoice_id'], 'allocation_invoice_scope')
                ->references(['school_id', 'student_id', 'id'])->on('fee_invoices')->restrictOnDelete();
            $t->unsignedBigInteger('amount_paisa');
            $t->unique(['school_id', 'payment_id', 'invoice_id'], 'allocation_invoice_once');
            $t->unique(['school_id', 'payment_id', 'id'], 'allocation_payment_id_scope');
            $t->index(['school_id', 'invoice_id', 'id'], 'allocation_by_invoice');
        });

        Schema::create('fee_receipts', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'payment_id', 'fee_payments', 'receipts_payment_fk');
            $t->string('receipt_no', 32);
            $t->string('school_name', 160);
            $t->string('student_name', 160);
            $t->string('admission_no', 32);
            $t->unique(['school_id', 'receipt_no'], 'receipt_number_once');
            $t->unique(['school_id', 'payment_id'], 'receipt_payment_once');
        });

        Schema::create('fee_adjustments', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'invoice_id', 'fee_invoices', 'adjustment_invoice_fk');
            $this->ref($t, 'created_by', 'users', 'adjustment_actor_fk');
            $t->string('kind', 10);
            $t->bigInteger('amount_paisa');
            $t->text('reason');
            $this->idempotency($t, 'adjustment_client_once', true);
            $t->index(['school_id', 'invoice_id', 'id'], 'adjustment_by_invoice');
        });

        Schema::create('fee_refunds', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'payment_id', 'fee_payments', 'refund_payment_fk');
            $this->ref($t, 'requested_by', 'users', 'refund_request_actor_fk');
            $this->ref($t, 'approved_by', 'users', 'refund_approval_actor_fk', true);
            $this->ref($t, 'reviewed_by', 'users', 'refund_review_actor_fk', true);
            $this->ref($t, 'settled_by', 'users', 'refund_settlement_actor_fk', true);
            $t->string('status', 10)->default('requested');
            $t->unsignedBigInteger('amount_paisa');
            $t->text('reason');
            $t->text('decision_reason')->nullable();
            $t->string('settlement_reference', 80)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('settled_at')->nullable();
            $this->idempotency($t, 'refund_client_once');
            $t->unique(['school_id', 'settlement_reference'], 'refund_external_settlement_once');
            $t->unique(['school_id', 'payment_id', 'id'], 'refund_payment_id_scope');
            $t->index(['school_id', 'payment_id', 'status'], 'refund_payment_state');
        });

        Schema::create('fee_reversals', function (Blueprint $t): void {
            $this->scope($t);
            $this->ref($t, 'payment_id', 'fee_payments', 'reversal_payment_fk');
            $this->ref($t, 'shift_id', 'cashier_shifts', 'reversal_shift_fk', true);
            $this->ref($t, 'created_by', 'users', 'reversal_actor_fk');
            $t->unsignedBigInteger('refund_id')->nullable();
            $t->foreign(['school_id', 'payment_id', 'refund_id'], 'reversal_refund_payment_scope')
                ->references(['school_id', 'payment_id', 'id'])->on('fee_refunds')->restrictOnDelete();
            $t->string('kind', 12);
            $t->unsignedBigInteger('amount_paisa');
            $t->text('reason');
            $t->date('business_date');
            $this->idempotency($t, 'reversal_client_once');
            $t->unique(['school_id', 'refund_id'], 'reversal_refund_once');
            $t->unique(['school_id', 'payment_id', 'id'], 'reversal_payment_scope');
            $t->index(['school_id', 'business_date', 'id'], 'reversal_business_date');
        });

        Schema::create('fee_allocation_reversals', function (Blueprint $t): void {
            $this->scope($t);
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('reversal_id');
            $t->unsignedBigInteger('allocation_id');
            $t->foreign(['school_id', 'payment_id', 'reversal_id'], 'allocation_reverse_payment_scope')
                ->references(['school_id', 'payment_id', 'id'])->on('fee_reversals')->restrictOnDelete();
            $t->foreign(['school_id', 'payment_id', 'allocation_id'], 'allocation_reverse_original_scope')
                ->references(['school_id', 'payment_id', 'id'])->on('fee_payment_allocations')->restrictOnDelete();
            $t->unsignedBigInteger('amount_paisa');
            $t->unique(['school_id', 'reversal_id', 'allocation_id'], 'allocation_reverse_operation_once');
            $t->index(['school_id', 'allocation_id', 'id'], 'allocation_reverse_by_original');
        });
    }

    public function down(): void
    {
        foreach ([
            'fee_allocation_reversals', 'fee_reversals', 'fee_refunds', 'fee_adjustments',
            'fee_receipts', 'fee_payment_allocations', 'fee_payments', 'cashier_reconciliations', 'cashier_shifts',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scope(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function ref(Blueprint $table, string $column, string $target, string $label, bool $nullable = false): void
    {
        $table->unsignedBigInteger($column)->nullable($nullable);
        $table->foreign(['school_id', $column], $label)->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }

    private function idempotency(Blueprint $table, string $index, bool $nullable = false): void
    {
        $table->uuid('client_key')->nullable($nullable);
        $table->string('request_hash', 64)->nullable($nullable);
        $table->unique(['school_id', 'client_key'], $index);
    }
};
