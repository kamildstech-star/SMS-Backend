<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fee_heads', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('code', 32);
            $t->string('name', 120);
            $t->boolean('is_active')->default(true);
            $t->unique(['school_id', 'code']);
        });
        Schema::create('fee_structures', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('year_id');
            $t->unsignedBigInteger('year_class_id');
            $t->string('name', 120);
            $t->date('starts_on');
            $t->unsignedBigInteger('late_fee_paisa')->default(0);
            $t->unsignedBigInteger('created_by');
            $t->foreign(['school_id', 'year_id', 'year_class_id'], 'fee_plan_offering_fk')
                ->references(['school_id', 'year_id', 'id'])->on('year_classes')->restrictOnDelete();
            $this->scopeReference($t, 'created_by', 'users', 'fee_plan_actor_fk');
            $t->unique(['school_id', 'year_id', 'year_class_id', 'starts_on'], 'fee_plan_effective_once');
            $t->unique(['school_id', 'year_id', 'id'], 'fee_plan_year_scope');
            $t->unique(['school_id', 'year_id', 'year_class_id', 'id'], 'fee_plan_offering_scope');
        });
        Schema::create('fee_structure_items', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('fee_structure_id');
            $t->unsignedBigInteger('fee_head_id');
            $t->string('label', 120);
            $t->unsignedBigInteger('amount_paisa');
            $t->unsignedSmallInteger('position');
            $this->scopeReference($t, 'fee_structure_id', 'fee_structures', 'fee_item_plan_fk');
            $this->scopeReference($t, 'fee_head_id', 'fee_heads', 'fee_item_head_fk');
            $t->unique(['school_id', 'fee_structure_id', 'fee_head_id'], 'fee_item_head_once');
        });
        Schema::create('student_fee_assignments', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('year_id');
            $t->unsignedBigInteger('enrollment_id');
            $t->unsignedBigInteger('fee_structure_id');
            $t->date('starts_on');
            $t->unsignedBigInteger('created_by');
            $this->scopeEnrollment($t, 'fee_assign_enrollment_fk');
            $t->foreign(['school_id', 'year_id', 'fee_structure_id'], 'fee_assign_plan_fk')
                ->references(['school_id', 'year_id', 'id'])->on('fee_structures')->restrictOnDelete();
            $this->scopeReference($t, 'created_by', 'users', 'fee_assign_actor_fk');
            $t->unique(['school_id', 'enrollment_id', 'starts_on'], 'fee_assign_effective_once');
        });
        Schema::create('fee_concessions', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('year_id');
            $t->unsignedBigInteger('enrollment_id');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->unsignedBigInteger('amount_paisa');
            $t->string('reason', 500);
            $t->unsignedBigInteger('created_by');
            $this->scopeEnrollment($t, 'fee_concession_enrollment_fk');
            $this->scopeReference($t, 'created_by', 'users', 'fee_concession_actor_fk');
            $t->unique(['school_id', 'enrollment_id', 'starts_on'], 'fee_concession_effective_once');
        });
        Schema::create('fee_periods', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('year_id');
            $t->char('month', 7);
            $t->date('cutoff_on');
            $t->date('due_on');
            $t->unsignedBigInteger('created_by');
            $this->scopeReference($t, 'year_id', 'academic_years', 'fee_period_year_fk');
            $this->scopeReference($t, 'created_by', 'users', 'fee_period_actor_fk');
            $t->unique(['school_id', 'year_id', 'month'], 'fee_period_month_once');
            $t->unique(['school_id', 'year_id', 'id'], 'fee_period_year_scope');
        });
        Schema::create('fee_invoices', function (Blueprint $t): void {
            $this->scoped($t);
            foreach (['student_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'period_id', 'created_by'] as $field) {
                $t->unsignedBigInteger($field);
            }
            $t->unsignedBigInteger('fee_structure_id')->nullable();
            $t->string('invoice_no', 40);
            $t->char('month', 7);
            $t->date('cutoff_on');
            $t->date('due_on');
            foreach (['student_name', 'class_name', 'section_name', 'school_name'] as $name) {
                $t->string($name, 160);
            }
            $t->string('admission_no', 40);
            $t->char('currency', 3)->default('PKR');
            foreach (['base_paisa', 'discount_paisa', 'issued_paisa', 'net_paid_paisa', 'balance_paisa', 'late_fee_paisa'] as $field) {
                $t->unsignedBigInteger($field)->default(0);
            }
            $t->bigInteger('adjustments_paisa')->default(0);
            $t->boolean('late_applied')->default(false);
            $this->scopeEnrollment($t, 'fee_invoice_enrollment_fk');
            $t->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], 'fee_invoice_section_fk')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
            $t->foreign(['school_id', 'year_id', 'year_class_id', 'fee_structure_id'], 'fee_invoice_plan_fk')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('fee_structures')->restrictOnDelete();
            $t->foreign(['school_id', 'year_id', 'period_id'], 'fee_invoice_period_fk')
                ->references(['school_id', 'year_id', 'id'])->on('fee_periods')->restrictOnDelete();
            $this->scopeReference($t, 'created_by', 'users', 'fee_invoice_actor_fk');
            $t->unique(['school_id', 'student_id', 'id'], 'fee_invoice_student_scope');
            $t->unique(['school_id', 'period_id', 'enrollment_id'], 'fee_invoice_period_enrollment_once');
            $t->unique(['school_id', 'invoice_no'], 'fee_invoice_number_once');
            $t->index(['school_id', 'year_id', 'month', 'due_on'], 'fee_invoice_period_due');
            $t->index(['school_id', 'student_id', 'due_on'], 'fee_invoice_statement');
        });
        Schema::create('fee_invoice_items', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('invoice_id');
            $t->unsignedBigInteger('fee_head_id')->nullable();
            $t->string('label', 120);
            $t->bigInteger('amount_paisa');
            $t->unsignedSmallInteger('position');
            $this->scopeReference($t, 'invoice_id', 'fee_invoices', 'fee_line_invoice_fk');
            $this->scopeReference($t, 'fee_head_id', 'fee_heads', 'fee_line_head_fk');
            $t->unique(['school_id', 'invoice_id', 'position'], 'fee_line_position_once');
        });
    }

    public function down(): void
    {
        foreach (['fee_invoice_items', 'fee_invoices', 'fee_periods', 'fee_concessions', 'student_fee_assignments', 'fee_structure_items', 'fee_structures', 'fee_heads'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scoped(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->timestamps();
        $t->unique(['school_id', 'id']);
    }

    private function scopeReference(Blueprint $t, string $column, string $table, string $name): void
    {
        $t->foreign(['school_id', $column], $name)->references(['school_id', 'id'])->on($table)->restrictOnDelete();
    }

    private function scopeEnrollment(Blueprint $t, string $name): void
    {
        $t->foreign(['school_id', 'student_id', 'year_id', 'enrollment_id'], $name)
            ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
    }
};
