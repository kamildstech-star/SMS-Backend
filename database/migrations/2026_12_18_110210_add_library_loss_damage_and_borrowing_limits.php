<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('library_policies', function (Blueprint $t): void {
            // Leave historical policies unmodified. A new explicitly configured version enables future checkout.
            $t->unsignedSmallInteger('student_open_limit')->nullable();
            $t->unsignedSmallInteger('staff_open_limit')->nullable();
            $t->unsignedInteger('lost_charge_paisa')->nullable();
            $t->unsignedInteger('damaged_charge_paisa')->nullable();
        });
        Schema::table('library_copies', function (Blueprint $t): void {
            $t->string('condition_status', 10)->default('good');
        });
        Schema::table('library_loans', function (Blueprint $t): void {
            // Keep these distinct from the scoped FK index prefixes. InnoDB can replace
            // an implicit FK index with an added covering index of the same prefix,
            // then refuse to remove that covering index during rollback.
            $t->index(['school_id', 'returned_on', 'student_id'], 'library_student_open');
            $t->index(['school_id', 'returned_on', 'staff_id'], 'library_staff_open');
        });
        Schema::create('library_loan_incidents', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('loan_id');
            $t->string('condition_status', 10);
            $t->string('reason', 500);
            $t->unsignedInteger('assessed_charge_paisa')->nullable();
            $t->date('recorded_on');
            $t->unique(['school_id', 'loan_id'], 'library_loan_one_incident');
            $t->foreign(['school_id', 'loan_id'], 'library_incident_loan_fk')
                ->references(['school_id', 'id'])->on('library_loans')->restrictOnDelete();
        });
        Schema::create('library_copy_restorations', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('incident_id');
            $t->string('reason', 500);
            $t->date('recorded_on');
            $t->unsignedInteger('expected_version');
            $t->unique(['school_id', 'incident_id'], 'library_incident_one_restoration');
            $t->foreign(['school_id', 'incident_id'], 'library_restoration_incident_fk')
                ->references(['school_id', 'id'])->on('library_loan_incidents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('library_loan_incidents')->exists()) {
            throw new RuntimeException('Restore a reviewed backup; this rollback would discard closed loan incidents.');
        }
        Schema::dropIfExists('library_copy_restorations');
        Schema::dropIfExists('library_loan_incidents');
        Schema::table('library_loans', function (Blueprint $t): void {
            $t->dropIndex('library_student_open');
            $t->dropIndex('library_staff_open');
        });
        Schema::table('library_copies', function (Blueprint $t): void {
            $t->dropColumn('condition_status');
        });
        Schema::table('library_policies', function (Blueprint $t): void {
            $t->dropColumn(['student_open_limit', 'staff_open_limit', 'lost_charge_paisa', 'damaged_charge_paisa']);
        });
    }

    private function scoped(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->unsignedBigInteger('actor_id');
        $t->foreign(['school_id', 'actor_id'])->references(['school_id', 'id'])->on('users')->restrictOnDelete();
        $t->timestamps();
        $t->unique(['school_id', 'id']);
    }
};
