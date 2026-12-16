<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('source_year_id');
            $table->unsignedInteger('result_revision');
            $table->unsignedBigInteger('actor_id');
            $table->foreign(['school_id', 'actor_id'], 'promotion_actor_scope')->references(['school_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['school_id', 'exam_id'], 'promotion_exam_scope')->references(['school_id', 'id'])->on('exams')->restrictOnDelete();
            $table->foreign(['school_id', 'source_year_id'], 'promotion_year_scope')->references(['school_id', 'id'])->on('academic_years')->restrictOnDelete();
            $table->uuid('idempotency_key');
            $table->string('request_hash', 64);
            $table->string('exam_name', 160);
            $table->string('reason', 500);
            $table->unsignedSmallInteger('row_count');
            $table->timestamps();
            $table->unique(['school_id', 'id'], 'promotion_batch_scope');
            $table->unique(['school_id', 'idempotency_key'], 'promotion_batch_key_once');
            $table->index(['school_id', 'exam_id', 'id'], 'promotion_batch_exam_index');
        });

        Schema::create('promotion_outcomes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('source_year_id');
            $table->unsignedBigInteger('source_enrollment_id');
            $table->unsignedBigInteger('source_result_id');
            $table->unsignedBigInteger('target_year_id')->nullable();
            $table->unsignedBigInteger('target_section_id')->nullable();
            $table->unsignedBigInteger('target_enrollment_id')->nullable();
            $table->string('student_name', 160);
            $table->string('admission_no', 50);
            $table->string('outcome', 12);
            $table->string('disposition', 12);
            $table->date('effective_on');
            $table->string('message', 220);
            $table->timestamps();
            $table->foreign(['school_id', 'batch_id'], 'promotion_outcome_batch_fk')->references(['school_id', 'id'])->on('promotion_batches')->restrictOnDelete();
            $table->foreign(['school_id', 'source_result_id'], 'promotion_result_scope')->references(['school_id', 'id'])->on('exam_results')->restrictOnDelete();
            $table->foreign(['school_id', 'target_section_id'], 'promotion_section_scope')->references(['school_id', 'id'])->on('sections')->restrictOnDelete();
            $table->foreign(['school_id', 'student_id', 'source_year_id', 'source_enrollment_id'], 'promotion_outcome_source_fk')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            $table->foreign(['school_id', 'student_id', 'target_year_id', 'target_enrollment_id'], 'promotion_outcome_target_fk')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            $table->unique(['school_id', 'source_year_id', 'student_id'], 'promotion_one_decision_per_year');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_outcomes');
        Schema::dropIfExists('promotion_batches');
    }
};
