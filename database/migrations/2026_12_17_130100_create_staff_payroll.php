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
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function scopedReference(Blueprint $table, string $field, string $target, string $key, bool $nullable = false): void
    {
        $table->unsignedBigInteger($field)->nullable($nullable);
        $table->foreign(['school_id', $field], $key)->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('payroll_components', function (Blueprint $table): void {
            $this->scoped($table);
            $table->string('code', 24);
            $table->string('name', 100);
            $table->enum('kind', ['allowance', 'deduction']);
            $table->boolean('is_active')->default(true);
            $table->unique(['school_id', 'code']);
        });
        Schema::create('payroll_structures', function (Blueprint $table): void {
            $this->scoped($table);
            $this->scopedReference($table, 'staff_id', 'staff', 'payroll_structure_staff_scope');
            $this->scopedReference($table, 'created_by', 'users', 'payroll_structure_creator_scope');
            $table->date('starts_on');
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('base_paisa');
            $table->unique(['school_id', 'staff_id', 'starts_on', 'version'], 'payroll_structure_version_once');
            $table->unique(['school_id', 'staff_id', 'id'], 'payroll_structure_staff_reference');
        });
        Schema::create('payroll_structure_items', function (Blueprint $table): void {
            $this->scoped($table);
            $this->scopedReference($table, 'structure_id', 'payroll_structures', 'payroll_item_structure_scope');
            $this->scopedReference($table, 'component_id', 'payroll_components', 'payroll_item_component_scope');
            $table->string('code', 24);
            $table->string('name', 100);
            $table->enum('kind', ['allowance', 'deduction']);
            $table->unsignedBigInteger('amount_paisa');
            $table->unique(['school_id', 'structure_id', 'component_id'], 'payroll_structure_component_once');
        });
        Schema::create('payroll_runs', function (Blueprint $table): void {
            $this->scoped($table);
            $this->scopedReference($table, 'staff_id', 'staff', 'payroll_staff_scope');
            $this->scopedReference($table, 'created_by', 'users', 'payroll_creator_scope');
            $this->scopedReference($table, 'submitted_by', 'users', 'payroll_submitter_scope', true);
            $this->scopedReference($table, 'finalized_by', 'users', 'payroll_approver_scope', true);
            $table->char('month', 7);
            $table->enum('status', ['draft', 'submitted', 'finalized'])->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('amount_revision')->default(1);
            $table->date('finalized_on')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->unique(['school_id', 'staff_id', 'month'], 'payroll_staff_month_once');
            $table->unique(['school_id', 'staff_id', 'id'], 'payroll_run_staff_reference');
            $table->index(['school_id', 'month', 'status', 'id'], 'payroll_month_report_scope');
        });
        Schema::create('payroll_amount_revisions', function (Blueprint $table): void {
            $this->scoped($table);
            $table->unsignedBigInteger('staff_id');
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('structure_id');
            $table->foreign(['school_id', 'staff_id', 'run_id'], 'payroll_revision_run_scope')
                ->references(['school_id', 'staff_id', 'id'])->on('payroll_runs')->restrictOnDelete();
            $table->foreign(['school_id', 'staff_id', 'structure_id'], 'payroll_revision_structure_scope')
                ->references(['school_id', 'staff_id', 'id'])->on('payroll_structures')->restrictOnDelete();
            $this->scopedReference($table, 'created_by', 'users', 'payroll_revision_creator_scope');
            $table->unsignedInteger('revision');
            $table->unsignedInteger('run_version');
            $table->string('school_name', 160);
            $table->string('staff_name', 160);
            $table->string('employee_no', 40);
            $table->unsignedBigInteger('base_paisa');
            $table->unsignedBigInteger('allowances_paisa');
            $table->unsignedBigInteger('deductions_paisa');
            $table->unsignedBigInteger('net_paisa');
            $table->json('items');
            $table->unique(['school_id', 'run_id', 'revision'], 'payroll_amount_revision_once');
        });
        Schema::create('payroll_returns', function (Blueprint $table): void {
            $this->scoped($table);
            $this->scopedReference($table, 'run_id', 'payroll_runs', 'payroll_return_run_scope');
            $this->scopedReference($table, 'reviewed_by', 'users', 'payroll_return_reviewer_scope');
            $table->unsignedInteger('version');
            $table->string('reason', 500);
            $table->unique(['school_id', 'run_id', 'version']);
        });
        Schema::create('payroll_payment_records', function (Blueprint $table): void {
            $this->scoped($table);
            $this->scopedReference($table, 'run_id', 'payroll_runs', 'payroll_payment_run_scope');
            $this->scopedReference($table, 'recorded_by', 'users', 'payroll_payment_recorder_scope');
            $table->date('paid_on');
            $table->string('reference', 64);
            $table->unique(['school_id', 'run_id']);
            $table->unique(['school_id', 'reference']);
        });
    }

    public function down(): void
    {
        foreach (['payroll_runs', 'payroll_structures', 'payroll_components'] as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Payroll records exist. Use a reviewed restore or forward recovery; do not drop payroll history.');
            }
        }

        Schema::dropIfExists('payroll_payment_records');
        Schema::dropIfExists('payroll_returns');
        Schema::dropIfExists('payroll_amount_revisions');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('payroll_structure_items');
        Schema::dropIfExists('payroll_structures');
        Schema::dropIfExists('payroll_components');
    }
};
