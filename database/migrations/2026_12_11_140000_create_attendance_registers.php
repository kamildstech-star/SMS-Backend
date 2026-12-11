<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->keepLegacyPlacementSectionIndex();
        // The register must refer to the same pupil and exact academic placement.
        Schema::table('enrollment_placements', function (Blueprint $table): void {
            $table->unique(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'id'], 'placement_attendance_scope');
        });

        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $this->scoped($table, 'att_session_school_id');
            $this->sectionColumns($table);
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], 'att_session_section_fk')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
            $table->date('attendance_date');
            $table->string('context_code', 20)->default('daily');
            $table->enum('status', ['draft', 'submitted', 'locked'])->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->string('year_name', 160);
            $table->string('class_name', 160);
            $table->string('section_name', 160);
            $table->text('holiday_override_reason')->nullable();
            $this->actor($table, 'created_by', 'att_session_creator_fk');
            $this->actor($table, 'submitted_by', 'att_session_submitter_fk', true);
            $table->timestamp('submitted_at')->nullable();
            $this->actor($table, 'locked_by', 'att_session_locker_fk', true);
            $table->timestamp('locked_at')->nullable();
            $table->unique(['school_id', 'section_id', 'attendance_date', 'context_code'], 'att_session_one_context_day');
            $table->unique(['school_id', 'year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code', 'id'], 'att_session_full_scope');
            $table->index(['school_id', 'attendance_date', 'status', 'id'], 'att_session_date_status');
            $table->index(['school_id', 'year_id', 'attendance_date', 'id'], 'att_session_year_dates');
        });

        Schema::create('student_attendance_records', function (Blueprint $table): void {
            $this->scoped($table, 'att_record_school_id');
            $this->sectionColumns($table);
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('placement_id');
            $table->unsignedBigInteger('student_id');
            $table->date('attendance_date');
            $table->string('context_code', 20)->default('daily');
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code', 'session_id'], 'att_record_session_scope_fk')
                ->references(['school_id', 'year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code', 'id'])
                ->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'placement_id'], 'att_record_placement_scope_fk')
                ->references(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'id'])
                ->on('enrollment_placements')->restrictOnDelete();
            $table->string('student_name', 160);
            $table->string('admission_no', 32);
            $table->enum('status', ['present', 'absent', 'late', 'leave'])->nullable();
            $table->enum('original_status', ['present', 'absent', 'late', 'leave'])->nullable();
            $table->boolean('approved_leave_at_submit')->default(false);
            $table->text('note')->nullable();
            $table->unsignedInteger('version')->default(1);
            $this->actor($table, 'marked_by', 'att_record_marker_fk', true);
            $table->unique(['school_id', 'session_id', 'id'], 'att_record_session_id_scope');
            $table->unique(['school_id', 'session_id', 'enrollment_id'], 'att_record_one_enrollment');
            $table->unique(['school_id', 'student_id', 'attendance_date', 'context_code'], 'att_record_one_pupil_context');
            $table->index(['school_id', 'placement_id', 'attendance_date'], 'att_record_placement_dates');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_attendance_records');
        Schema::dropIfExists('attendance_sessions');
        $this->keepLegacyPlacementSectionIndex();
        Schema::table('enrollment_placements', fn (Blueprint $table) => $table->dropUnique('placement_attendance_scope'));
    }

    private function keepLegacyPlacementSectionIndex(): void
    {
        // InnoDB can replace the implicit Phase 3 section FK index with the wider attendance
        // UNIQUE index. Keep an explicit legacy support index (including when rolling back
        // an early installation) so dropping the attendance index never weakens that FK.
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            || Schema::hasIndex('enrollment_placements', 'placement_section_legacy_fk_idx')) {
            return;
        }

        Schema::table('enrollment_placements', fn (Blueprint $table) => $table
            ->index(['school_id', 'year_id', 'year_class_id', 'section_id'], 'placement_section_legacy_fk_idx'));
    }

    private function scoped(Blueprint $table, string $index): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id'], $index);
        $table->timestamps();
    }

    private function sectionColumns(Blueprint $table): void
    {
        $table->unsignedBigInteger('year_id');
        $table->unsignedBigInteger('year_class_id');
        $table->unsignedBigInteger('section_id');
    }

    private function actor(Blueprint $table, string $column, string $key, bool $nullable = false): void
    {
        $table->unsignedBigInteger($column)->nullable($nullable);
        $table->foreign(['school_id', $column], $key)->references(['school_id', 'id'])->on('users')->restrictOnDelete();
    }
};
