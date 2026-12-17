<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['hr_departments', 'hr_designations', 'hr_leave_types'] as $catalog) {
            Schema::create($catalog, function (Blueprint $t): void {
                $this->scoped($t);
                $t->string('code', 32);
                $t->string('name', 120);
                $t->boolean('is_active')->default(true);
                $t->unique(['school_id', 'code']);
            });
        }

        Schema::create('hr_staff_details', function (Blueprint $t): void {
            $this->scoped($t);
            $this->belongs($t, 'staff_id', 'staff', 'hr_details_staff');
            $this->belongs($t, 'department_id', 'hr_departments', 'hr_details_department', nullable: true);
            $this->belongs($t, 'designation_id', 'hr_designations', 'hr_details_designation', nullable: true);
            $t->date('hired_on')->nullable();
            $t->unique(['school_id', 'staff_id']);
        });

        Schema::create('hr_leave_requests', function (Blueprint $t): void {
            $this->scoped($t);
            $this->belongs($t, 'staff_id', 'staff', 'hr_leave_staff');
            $this->belongs($t, 'leave_type_id', 'hr_leave_types', 'hr_leave_type');
            $this->belongs($t, 'requested_by', 'users', 'hr_leave_requester');
            $this->belongs($t, 'reviewed_by', 'users', 'hr_leave_reviewer', nullable: true);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('reason', 500);
            $t->string('review_reason', 500)->nullable();
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('reviewed_at')->nullable();
            $t->unique(['school_id', 'staff_id', 'id'], 'hr_leave_staff_reference');
            $t->index(['school_id', 'staff_id', 'status', 'starts_on', 'ends_on'], 'hr_leave_overlap');
            $t->index(['school_id', 'status', 'starts_on', 'id'], 'hr_leave_listing');
        });

        Schema::create('hr_staff_attendance', function (Blueprint $t): void {
            $this->scoped($t);
            $this->belongs($t, 'staff_id', 'staff', 'hr_attendance_staff');
            $t->unsignedBigInteger('leave_request_id')->nullable();
            $t->foreign(['school_id', 'staff_id', 'leave_request_id'], 'hr_attendance_leave')
                ->references(['school_id', 'staff_id', 'id'])->on('hr_leave_requests')->restrictOnDelete();
            $this->belongs($t, 'recorded_by', 'users', 'hr_attendance_actor');
            $t->date('attendance_on');
            $t->enum('status', ['present', 'absent', 'late', 'leave']);
            $t->unsignedInteger('version')->default(1);
            $t->unique(['school_id', 'staff_id', 'attendance_on'], 'hr_attendance_one_per_day');
            $t->index(['school_id', 'attendance_on', 'staff_id'], 'hr_attendance_by_day');
        });

        Schema::create('hr_attendance_revisions', function (Blueprint $t): void {
            $this->scoped($t);
            $this->belongs($t, 'attendance_id', 'hr_staff_attendance', 'hr_revision_attendance');
            $this->belongs($t, 'leave_request_id', 'hr_leave_requests', 'hr_revision_leave', nullable: true);
            $this->belongs($t, 'changed_by', 'users', 'hr_revision_actor');
            $t->enum('previous_status', ['present', 'absent', 'late', 'leave'])->nullable();
            $t->enum('status', ['present', 'absent', 'late', 'leave']);
            $t->unsignedInteger('version');
            $t->string('reason', 500)->nullable();
            $t->unique(['school_id', 'attendance_id', 'version'], 'hr_attendance_revision_once');
        });
    }

    public function down(): void
    {
        $tables = ['hr_attendance_revisions', 'hr_staff_attendance', 'hr_leave_requests', 'hr_staff_details', 'hr_leave_types', 'hr_designations', 'hr_departments'];
        foreach ($tables as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('HR history exists. Preserve it using a forward fix or a reviewed restore.');
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scoped(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->unique(['school_id', 'id']);
        $t->timestamps();
    }

    private function belongs(Blueprint $t, string $field, string $target, string $name, bool $nullable = false): void
    {
        $t->unsignedBigInteger($field)->nullable($nullable);
        $t->foreign(['school_id', $field], $name)->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }
};
