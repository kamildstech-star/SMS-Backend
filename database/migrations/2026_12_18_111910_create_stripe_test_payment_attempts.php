<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_test_attempts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id')->constrained()->restrictOnDelete();
            foreach (['user_id', 'student_id', 'invoice_id'] as $key) {
                $t->unsignedBigInteger($key);
            }
            $t->uuid('reference')->unique('stripe_test_reference_unique');
            $t->uuid('request_key');
            $t->unsignedBigInteger('active_invoice_id')->nullable();
            $t->unsignedBigInteger('amount_paisa');
            $t->char('currency', 3);
            $t->char('invoice_fingerprint', 64);
            $t->string('status', 20);
            $t->string('session_id', 200)->nullable()->unique('stripe_test_unique_session');
            $t->text('encrypted_checkout_url')->nullable();
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['school_id', 'id'], 'stripe_test_attempt_scoped_id');
            $t->unique(['school_id', 'user_id', 'request_key'], 'stripe_test_one_client_request');
            $t->unique(['school_id', 'active_invoice_id'], 'stripe_test_one_active_invoice');
            $t->index(['school_id', 'student_id', 'user_id', 'id'], 'stripe_test_parent_history');
            $t->foreign(['school_id', 'user_id'], 'stripe_test_attempt_user_fk')
                ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
            $t->foreign(['school_id', 'student_id'], 'stripe_test_attempt_student_fk')
                ->references(['school_id', 'id'])->on('students')->restrictOnDelete();
            $t->foreign(['school_id', 'student_id', 'invoice_id'], 'stripe_test_attempt_invoice_fk')
                ->references(['school_id', 'student_id', 'id'])->on('fee_invoices')->restrictOnDelete();
        });
        Schema::create('stripe_test_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('school_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('attempt_id');
            $t->string('event_id', 200)->unique('stripe_test_event_once');
            $t->string('kind', 60);
            $t->timestamps();
            $t->foreign(['school_id', 'attempt_id'], 'stripe_test_event_attempt_fk')
                ->references(['school_id', 'id'])->on('stripe_test_attempts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('stripe_test_attempts')->exists()) {
            throw new RuntimeException('Restore a verified sandbox backup instead of removing Stripe test evidence.');
        }
        Schema::dropIfExists('stripe_test_events');
        Schema::dropIfExists('stripe_test_attempts');
    }
};
