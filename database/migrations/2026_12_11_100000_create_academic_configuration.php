<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unique(['school_id', 'id'], 'users_school_id_pair');
        });

        Schema::create('academic_years', function (Blueprint $table) {
            $this->scoped($table);
            $this->codeName($table);
            $this->dates($table);
            $table->enum('status', ['planned', 'open', 'closed'])->default('planned');
            $table->unique(['school_id', 'code']);
            $table->index(['school_id', 'starts_on', 'ends_on'], 'academic_years_by_date');
        });

        Schema::create('active_academic_years', function (Blueprint $table) {
            $table->foreignId('school_id')->primary()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('year_id');
            $table->timestamps();
            $table->foreign(['school_id', 'year_id'], 'current_academic_year_scope')
                ->references(['school_id', 'id'])->on('academic_years')->restrictOnDelete();
        });

        Schema::create('academic_terms', function (Blueprint $table) {
            $this->scoped($table);
            $this->year($table);
            $this->codeName($table);
            $this->dates($table);
            $this->active($table);
            $table->unique(['school_id', 'year_id', 'code'], 'academic_terms_scope_code');
            $table->index(['school_id', 'year_id', 'starts_on'], 'academic_terms_by_date');
        });

        foreach (['classes', 'subjects'] as $catalog) {
            Schema::create($catalog, function (Blueprint $table) {
                $this->scoped($table);
                $this->codeName($table);
                $this->active($table);
                $table->unique(['school_id', 'code']);
            });
        }

        Schema::create('grading_scales', function (Blueprint $table) {
            $this->scoped($table);
            $this->codeName($table);
            $table->unsignedInteger('version');
            $this->active($table);
            $table->unique(['school_id', 'code', 'version'], 'grading_scales_scope_version');
        });

        Schema::create('grading_bands', function (Blueprint $table) {
            $this->scoped($table);
            $table->unsignedBigInteger('grading_scale_id');
            $table->string('name', 50);
            $table->decimal('min_score', 5, 2);
            $table->decimal('max_score', 5, 2);
            $table->unsignedSmallInteger('position');
            $table->foreign(['school_id', 'grading_scale_id'], 'grading_bands_scale_scope')
                ->references(['school_id', 'id'])->on('grading_scales')->restrictOnDelete();
            $table->unique(['school_id', 'grading_scale_id', 'position'], 'grading_bands_scope_position');
            $table->unique(['school_id', 'grading_scale_id', 'min_score'], 'grading_bands_scope_minimum');
        });

        Schema::create('year_classes', function (Blueprint $table) {
            $this->scoped($table);
            $this->year($table);
            $table->unsignedBigInteger('class_id');
            $table->unsignedBigInteger('grading_scale_id')->nullable();
            $this->active($table);
            $table->foreign(['school_id', 'class_id'], 'year_classes_class_scope')
                ->references(['school_id', 'id'])->on('classes')->restrictOnDelete();
            $table->foreign(['school_id', 'grading_scale_id'], 'year_classes_scale_scope')
                ->references(['school_id', 'id'])->on('grading_scales')->restrictOnDelete();
            $table->unique(['school_id', 'year_id', 'class_id'], 'year_classes_offering_unique');
            $table->unique(['school_id', 'year_id', 'id'], 'year_classes_year_scope');
        });

        Schema::create('sections', function (Blueprint $table) {
            $this->scoped($table);
            $this->yearClass($table);
            $this->codeName($table);
            $table->unsignedSmallInteger('capacity')->nullable();
            $this->active($table);
            $table->unique(['school_id', 'year_id', 'year_class_id', 'code'], 'sections_offering_code');
            $table->unique(['school_id', 'year_id', 'year_class_id', 'id'], 'sections_offering_scope');
        });

        Schema::create('class_subjects', function (Blueprint $table) {
            $this->scoped($table);
            $this->yearClass($table);
            $table->unsignedBigInteger('subject_id');
            $table->boolean('is_elective')->default(false);
            $this->active($table);
            $table->foreign(['school_id', 'subject_id'], 'class_subjects_subject_scope')
                ->references(['school_id', 'id'])->on('subjects')->restrictOnDelete();
            $table->unique(['school_id', 'year_id', 'year_class_id', 'subject_id'], 'class_subjects_offering_unique');
            $table->unique(['school_id', 'year_id', 'year_class_id', 'id'], 'class_subjects_offering_scope');
        });

        Schema::create('staff', function (Blueprint $table) {
            $this->scoped($table);
            $table->string('employee_no', 40);
            $table->string('name', 160);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_teaching_eligible')->default(true);
            $this->active($table);
            $table->foreign(['school_id', 'user_id'], 'staff_optional_user_scope')
                ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
            $table->unique(['school_id', 'employee_no']);
            $table->unique(['school_id', 'user_id']);
        });

        Schema::create('teacher_assignments', function (Blueprint $table) {
            $this->scoped($table);
            $this->yearClass($table);
            $table->unsignedBigInteger('section_id');
            $table->unsignedBigInteger('class_subject_id')->nullable();
            $table->unsignedBigInteger('subject_context')->storedAs('coalesce(class_subject_id, 0)');
            $table->unsignedBigInteger('staff_id');
            $table->enum('role', ['homeroom', 'subject']);
            $this->dates($table, nullableEnd: true);
            $this->active($table);
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], 'teacher_section_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
            $table->foreign(['school_id', 'year_id', 'year_class_id', 'class_subject_id'], 'teacher_subject_scope')
                ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('class_subjects')->restrictOnDelete();
            $table->foreign(['school_id', 'staff_id'], 'teacher_staff_scope')
                ->references(['school_id', 'id'])->on('staff')->restrictOnDelete();
            $table->unique(['school_id', 'section_id', 'staff_id', 'subject_context', 'starts_on'], 'teacher_assignment_unique');
            $table->index(['school_id', 'staff_id', 'year_id', 'ends_on'], 'teacher_staff_by_year');
        });

        Schema::create('school_holidays', function (Blueprint $table) {
            $this->scoped($table);
            $this->year($table);
            $table->string('name', 160);
            $table->enum('kind', ['holiday', 'event']);
            $this->dates($table);
            $this->active($table);
            $table->unique(['school_id', 'year_id', 'name', 'starts_on', 'ends_on'], 'school_holidays_duplicate');
            $table->index(['school_id', 'year_id', 'starts_on'], 'school_holidays_by_date');
        });
    }

    public function down(): void
    {
        foreach (['school_holidays', 'teacher_assignments', 'staff', 'class_subjects', 'sections', 'year_classes',
            'grading_bands', 'grading_scales', 'subjects', 'classes', 'academic_terms', 'active_academic_years', 'academic_years'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_school_id_pair');
        });
    }

    private function scoped(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function year(Blueprint $table): void
    {
        $table->unsignedBigInteger('year_id');
        $table->foreign(['school_id', 'year_id'])->references(['school_id', 'id'])->on('academic_years')->restrictOnDelete();
    }

    private function yearClass(Blueprint $table): void
    {
        $table->unsignedBigInteger('year_id');
        $table->unsignedBigInteger('year_class_id');
        $table->foreign(['school_id', 'year_id', 'year_class_id'])
            ->references(['school_id', 'year_id', 'id'])->on('year_classes')->restrictOnDelete();
    }

    private function codeName(Blueprint $table): void
    {
        $table->string('code', 40);
        $table->string('name', 160);
    }

    private function dates(Blueprint $table, bool $nullableEnd = false): void
    {
        $table->date('starts_on');
        $table->date('ends_on')->nullable($nullableEnd);
    }

    private function active(Blueprint $table): void
    {
        $table->boolean('is_active')->default(true);
    }
};
