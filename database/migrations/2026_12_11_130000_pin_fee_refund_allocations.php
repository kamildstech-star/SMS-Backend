<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_refund_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->unsignedBigInteger('refund_id');
            $table->unsignedBigInteger('allocation_id');
            $table->unsignedBigInteger('amount_paisa');
            $table->timestamps();
            $table->foreign(['school_id', 'payment_id', 'refund_id'], 'refund_selection_refund_scope')
                ->references(['school_id', 'payment_id', 'id'])->on('fee_refunds')->restrictOnDelete();
            $table->foreign(['school_id', 'payment_id', 'allocation_id'], 'refund_selection_original_scope')
                ->references(['school_id', 'payment_id', 'id'])->on('fee_payment_allocations')->restrictOnDelete();
            $table->unique(['school_id', 'refund_id', 'allocation_id'], 'refund_selection_once');
            $table->index(['school_id', 'allocation_id', 'refund_id'], 'refund_selection_reservation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_refund_allocations');
    }
};
