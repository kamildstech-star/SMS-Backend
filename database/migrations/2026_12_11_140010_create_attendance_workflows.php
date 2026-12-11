<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_leave_requests', function (Blueprint $table): void {
            $this->workflow($table, 'student_leave');
            $table->unsignedBigInteger('year_id');
            $table->unsignedBigInteger('year_class_id');
            $table->unsignedBigInteger('section_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('placement_id');
            $table->unsignedBigInteger('student_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->foreign(
                ['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'placement_id'],
                'student_leave_placement_scope'
            )->references(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'id'])
                ->on('enrollment_placements')->restrictOnDelete();
            $table->index(['school_id', 'student_id', 'status', 'starts_on', 'ends_on'], 'student_leave_overlap');
            $table->index(['school_id', 'placement_id', 'status', 'starts_on', 'ends_on'], 'student_leave_register_hint');
            $table->index(['school_id', 'year_id', 'section_id', 'status', 'id'], 'student_leave_queue_filter');
        });

        Schema::create('student_attendance_amendments', function (Blueprint $table): void {
            $this->workflow($table, 'student_att_amendment');
            $table->unsignedBigInteger('record_id');
            $table->unsignedInteger('expected_record_version');
            $table->enum('old_status', ['present', 'absent', 'late', 'leave']);
            $table->enum('new_status', ['present', 'absent', 'late', 'leave']);
            $table->unsignedBigInteger('pending_context')->storedAs("case when status = 'requested' then record_id else null end");
            $table->foreign(['school_id', 'record_id'], 'student_att_amendment_record_scope')
                ->references(['school_id', 'id'])->on('student_attendance_records')->restrictOnDelete();
            $table->unique(['school_id', 'pending_context'], 'student_att_amendment_one_pending');
            $table->index(['school_id', 'status', 'id'], 'student_att_amendment_queue_filter');
        });
    }

    private function workflow(Blueprint $table, string $prefix): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->text('reason');
        $table->enum('status', ['requested', 'approved', 'rejected'])->default('requested');
        $table->unsignedInteger('version')->default(1);
        $table->unsignedBigInteger('requested_by');
        $table->unsignedBigInteger('reviewed_by')->nullable();
        $table->text('decision_reason')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->timestamps();
        $table->unique(['school_id', 'id'], $prefix.'_scope');
        $table->foreign(['school_id', 'requested_by'], $prefix.'_requester_scope')
            ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
        $table->foreign(['school_id', 'reviewed_by'], $prefix.'_reviewer_scope')
            ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::dropIfExists('student_attendance_amendments');
        Schema::dropIfExists('student_leave_requests');
    }
};
