<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_test_fee_outcomes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('invoice_id');
            $t->string('intent_id', 100)->unique();
            $t->unsignedBigInteger('received_minor');
            $t->char('received_currency', 3);
            $t->unsignedBigInteger('amount_paisa');
            $t->char('currency', 3)->default('PKR');
            $t->enum('status', ['simulated', 'unapplied']);
            $t->string('reason', 40)->nullable();
            $t->string('receipt_no', 44)->nullable()->unique();
            $t->unsignedBigInteger('simulated_invoice_claim')->nullable()
                ->storedAs("CASE WHEN status = 'simulated' THEN invoice_id ELSE NULL END");
            $t->timestamp('created_at');
            $t->foreign(['school_id', 'attempt_id'], 'stripe_test_outcome_attempt')
                ->references(['school_id', 'id'])->on('stripe_test_attempts')->restrictOnDelete();
            $t->foreign(['school_id', 'student_id', 'invoice_id'], 'stripe_test_outcome_invoice')
                ->references(['school_id', 'student_id', 'id'])->on('fee_invoices')->restrictOnDelete();
            $t->unique(['school_id', 'attempt_id'], 'stripe_test_outcome_once');
            $t->unique(['school_id', 'simulated_invoice_claim'], 'stripe_test_invoice_once');
        });
    }

    public function down(): void
    {
        if (DB::table('stripe_test_fee_outcomes')->exists()) {
            throw new RuntimeException('Preserve the immutable Stripe sandbox evidence instead of reverting these records.');
        }
        Schema::dropIfExists('stripe_test_fee_outcomes');
    }
};
