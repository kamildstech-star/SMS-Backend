<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function scoped(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unsignedBigInteger('staff_id');
        $table->foreign(['school_id', 'staff_id'])->references(['school_id', 'id'])->on('staff')->restrictOnDelete();
        $table->uuid('idempotency_key');
        $table->char('request_hash', 64);
        $table->unique(['school_id', 'id']);
        $table->unique(['school_id', 'staff_id', 'id'], $table->getTable().'_staff_scope');
        $table->unique(['school_id', 'idempotency_key'], $table->getTable().'_request_once');
        $table->timestamps();
    }

    private function user(Blueprint $table, string $field, bool $nullable = false): void
    {
        $table->unsignedBigInteger($field)->nullable($nullable);
        $table->foreign(['school_id', $field])->references(['school_id', 'id'])->on('users')->restrictOnDelete();
    }

    private function run(Blueprint $table): void
    {
        $table->unsignedBigInteger('run_id');
        $table->foreign(['school_id', 'staff_id', 'run_id'], $table->getTable().'_run_scope')
            ->references(['school_id', 'staff_id', 'id'])->on('payroll_runs')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('payroll_advances', function (Blueprint $table): void {
            $this->scoped($table);
            $this->user($table, 'recorded_by');
            $table->unsignedBigInteger('amount_paisa');
            $table->date('disbursed_on');
            $table->string('reference', 64);
            $table->unique(['school_id', 'reference']);
            $table->index(['school_id', 'disbursed_on', 'staff_id']);
        });
        Schema::create('payroll_adjustments', function (Blueprint $table): void {
            $this->scoped($table);
            $this->run($table);
            $this->user($table, 'requested_by');
            $table->unsignedBigInteger('advance_id')->nullable();
            $table->foreign(['school_id', 'staff_id', 'advance_id'], 'payroll_recovery_advance_scope')
                ->references(['school_id', 'staff_id', 'id'])->on('payroll_advances')->restrictOnDelete();
            $table->enum('kind', ['advance_recovery', 'increase', 'decrease']);
            $table->unsignedBigInteger('amount_paisa');
            $table->date('requested_on');
            $table->string('reason', 500);
            $table->index(['school_id', 'run_id', 'id']);
            $table->index(['school_id', 'advance_id', 'id']);
        });
        // A request is itself immutable; the terminal decision is appended at most once.
        Schema::create('payroll_adjustment_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('adjustment_id');
            $table->foreign(['school_id', 'adjustment_id'], 'payroll_decision_adjustment_scope')
                ->references(['school_id', 'id'])->on('payroll_adjustments')->restrictOnDelete();
            $this->user($table, 'decided_by');
            $table->enum('decision', ['approved', 'rejected']);
            $table->date('decided_on');
            $table->string('reason', 500);
            $table->timestamps();
            $table->unique(['school_id', 'adjustment_id'], 'payroll_decision_once');
            $table->index(['school_id', 'decided_on', 'decision'], 'payroll_decision_period');
        });
        Schema::create('payroll_settlements', function (Blueprint $table): void {
            $this->scoped($table);
            $this->run($table);
            $this->user($table, 'recorded_by');
            $table->unsignedBigInteger('amount_paisa');
            $table->date('paid_on');
            $table->string('reference', 64);
            $table->unique(['school_id', 'reference']);
            $table->index(['school_id', 'run_id', 'id']);
            $table->index(['school_id', 'paid_on', 'staff_id']);
        });
    }

    public function down(): void
    {
        foreach (['payroll_settlements', 'payroll_adjustment_decisions', 'payroll_adjustments', 'payroll_advances'] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Advance, adjustment or settlement history exists. Use a reviewed restore or a forward migration.');
            }
        }

        Schema::dropIfExists('payroll_settlements');
        Schema::dropIfExists('payroll_adjustment_decisions');
        Schema::dropIfExists('payroll_adjustments');
        Schema::dropIfExists('payroll_advances');
    }
};
