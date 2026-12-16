<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function scope(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function pair(Blueprint $table, string $column, string $target): void
    {
        $table->unsignedBigInteger($column);
        $table->foreign(['school_id', $column])->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::table('academic_terms', function (Blueprint $table) {
            $table->unique(['school_id', 'year_id', 'id'], 'academic_terms_exam_year_scope');
        });

        Schema::create('exam_types', function (Blueprint $table) {
            $this->scope($table);
            $table->string('code', 32);
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->unique(['school_id', 'code']);
        });

        Schema::create('exams', function (Blueprint $table) {
            $this->scope($table);
            $this->pair($table, 'exam_type_id', 'exam_types');
            $table->unsignedBigInteger('term_id');
            $table->unsignedBigInteger('year_id');
            $table->unsignedBigInteger('year_class_id');
            $table->unsignedBigInteger('section_id');
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], 'exam_section_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
            $table->unique(['school_id', 'year_id', 'year_class_id', 'id'], 'exam_class_scope');
            $table->unique(['school_id', 'year_id', 'year_class_id', 'section_id', 'id'], 'exam_roster_parent_scope');
            $table->foreign(['school_id', 'year_id', 'term_id'], 'exam_term_year_scope')
                ->references(['school_id', 'year_id', 'id'])->on('academic_terms')->restrictOnDelete();
            $table->date('roster_on');
            $table->string('name', 140);
            $table->string('type_name', 120);
            $table->string('term_name', 160);
            $table->string('year_name', 160);
            $table->string('class_name', 160);
            $table->string('section_name', 160);
            $table->string('school_name', 160);
            $table->unsignedSmallInteger('pass_basis_points');
            $table->json('grading_snapshot')->nullable();
            $table->enum('status', ['draft', 'submitted', 'approved', 'published'])->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('published_revision')->default(0);
            $table->dateTime('published_at')->nullable();
            foreach (['submitted_by', 'approved_by'] as $actor) {
                $table->unsignedBigInteger($actor)->nullable();
                $table->foreign(['school_id', $actor])->references(['school_id', 'id'])->on('users')->restrictOnDelete();
            }
            $table->unique(['school_id', 'term_id', 'section_id', 'name'], 'exam_name_unique');
            $table->index(['school_id', 'year_id', 'section_id', 'status'], 'exam_catalog_filter');
        });

        Schema::create('exam_subjects', function (Blueprint $table) {
            $this->scope($table);
            $table->unsignedBigInteger('year_id');
            $table->unsignedBigInteger('year_class_id');
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('class_subject_id');
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'exam_id'], 'exam_subject_exam_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('exams')->restrictOnDelete();
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'class_subject_id'], 'exam_subject_course_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('class_subjects')->restrictOnDelete();
            $table->unique(['school_id', 'exam_id', 'id'], 'exam_subject_child_scope');
            $table->unique(['school_id', 'exam_id', 'class_subject_id'], 'exam_subject_course_unique');
            $table->string('name', 160);
            $table->unsignedInteger('max_hundredths');
            $table->date('scheduled_on');
            $table->time('starts_at');
            $table->time('ends_at');
        });

        Schema::create('exam_roster', function (Blueprint $table) {
            $this->scope($table);
            foreach (['exam_id', 'student_id', 'enrollment_id', 'placement_id', 'year_id', 'year_class_id', 'section_id'] as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id', 'exam_id'], 'exam_roster_exam_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'section_id', 'id'])->on('exams')->restrictOnDelete();
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'placement_id'], 'exam_roster_placement_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'id'])
                ->on('enrollment_placements')->restrictOnDelete();
            $table->unique(['school_id', 'exam_id', 'student_id'], 'exam_roster_one_student');
            $table->unique(['school_id', 'exam_id', 'student_id', 'enrollment_id', 'placement_id'], 'exam_roster_result_scope');
            $table->string('name', 160);
            $table->string('admission_no', 50);
        });

        Schema::create('exam_marks', function (Blueprint $table) {
            $this->scope($table);
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('exam_subject_id');
            $table->unsignedBigInteger('student_id');
            $table->enum('status', ['scored', 'absent', 'exempt']);
            $table->unsignedInteger('score_hundredths')->nullable();
            $this->pair($table, 'recorded_by', 'users');
            $table->unique(['school_id', 'exam_subject_id', 'student_id'], 'exam_one_subject_mark');
            $table->foreign(['school_id', 'exam_id', 'exam_subject_id'], 'exam_mark_subject_scope')
                ->references(['school_id', 'exam_id', 'id'])->on('exam_subjects')->restrictOnDelete();
            $table->foreign(['school_id', 'exam_id', 'student_id'], 'exam_mark_roster_scope')
                ->references(['school_id', 'exam_id', 'student_id'])->on('exam_roster')->restrictOnDelete();
        });

        Schema::create('exam_results', function (Blueprint $table) {
            $this->scope($table);
            foreach (['exam_id', 'student_id', 'enrollment_id', 'placement_id'] as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->foreign(['school_id', 'exam_id', 'student_id', 'enrollment_id', 'placement_id'], 'exam_result_roster_scope')
                ->references(['school_id', 'exam_id', 'student_id', 'enrollment_id', 'placement_id'])->on('exam_roster')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('earned_hundredths');
            $table->unsignedBigInteger('max_hundredths');
            $table->unsignedSmallInteger('percentage_basis_points')->nullable();
            $table->enum('outcome', ['pass', 'fail', 'not_assessed']);
            $table->string('grade', 50)->nullable();
            $table->json('snapshot');
            $table->unique(['school_id', 'exam_id', 'revision', 'student_id'], 'exam_result_once');
            $table->index(['school_id', 'student_id', 'exam_id', 'revision'], 'exam_student_results_history');
        });
    }

    public function down(): void
    {
        foreach (['exam_results', 'exam_marks', 'exam_roster', 'exam_subjects', 'exams', 'exam_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('academic_terms', function (Blueprint $table) {
            $table->dropUnique('academic_terms_exam_year_scope');
        });
    }
};
