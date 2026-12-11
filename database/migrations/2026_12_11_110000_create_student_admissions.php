<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_sequences', function (Blueprint $t): void {
            $t->foreignId('school_id')->constrained()->restrictOnDelete();
            $t->string('sequence_type', 32);
            $t->unsignedBigInteger('last_value');
            $t->primary(['school_id', 'sequence_type']);
        });

        Schema::create('admission_enquiries', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('reference', 32);
            $t->string('student_name', 160);
            $t->string('contact_name', 160);
            $t->string('contact_phone', 32);
            $t->text('notes')->nullable();
            $t->string('status', 16)->default('open');
            $t->unique(['school_id', 'reference']);
            $t->index(['school_id', 'status', 'id']);
        });

        Schema::create('guardians', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('name', 160);
            $t->string('phone', 32)->nullable();
            $t->string('email', 254)->nullable();
            $t->string('address', 500)->nullable();
            $t->text('notes')->nullable();
            $t->index(['school_id', 'name', 'id']);
        });

        Schema::create('admission_applications', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('reference', 32);
            $t->unsignedBigInteger('enquiry_id')->nullable();
            $this->scopeReference($t, 'enquiry_id', 'admission_enquiries', 'apps_enquiry_fk');
            $t->string('name', 160);
            $t->date('date_of_birth');
            $this->target($t, 'apps');
            $t->date('starts_on');
            $t->string('contact_name', 160)->nullable();
            $t->string('contact_phone', 32)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 16)->default('draft');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $this->scopeReference($t, 'reviewed_by', 'users', 'apps_review_actor_fk');
            $this->scopeReference($t, 'decided_by', 'users', 'apps_decide_actor_fk');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->text('decision_reason')->nullable();
            $t->unique(['school_id', 'reference']);
            $t->index(['school_id', 'status', 'id']);
            $t->index(['school_id', 'year_id', 'status', 'id']);
        });

        Schema::create('admission_application_guardians', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('application_id');
            $this->scopeReference($t, 'application_id', 'admission_applications', 'app_guard_match_app_fk');
            $t->unsignedBigInteger('guardian_id');
            $this->scopeReference($t, 'guardian_id', 'guardians', 'app_guard_match_guard_fk');
            $t->string('relationship', 48);
            $t->unique(['school_id', 'application_id', 'guardian_id'], 'app_guard_match_unique');
        });

        Schema::create('students', function (Blueprint $t): void {
            $this->scoped($t);
            $t->string('admission_no', 32);
            $t->unsignedBigInteger('admission_application_id')->nullable();
            $this->scopeReference($t, 'admission_application_id', 'admission_applications', 'students_application_fk');
            $t->string('name', 160);
            $t->date('date_of_birth');
            $t->string('identity_fingerprint', 64);
            $t->string('status', 16)->default('inactive');
            $t->string('contact_phone', 32)->nullable();
            $t->string('email', 254)->nullable();
            $t->string('address', 500)->nullable();
            $t->text('notes')->nullable();
            $t->unique(['school_id', 'admission_no']);
            $t->unique(['school_id', 'admission_application_id'], 'student_source_application_once');
            $t->unique(['school_id', 'identity_fingerprint'], 'student_identity_review_key');
            $t->index(['school_id', 'status', 'id']);
            $t->index(['school_id', 'name', 'id']);
        });

        Schema::create('enrollments', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $this->scopeReference($t, 'student_id', 'students', 'annual_student_fk');
            $t->unsignedBigInteger('year_id');
            $this->scopeReference($t, 'year_id', 'academic_years', 'annual_year_fk');
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('status', 16)->default('active');
            $t->unique(['school_id', 'student_id', 'year_id'], 'one_annual_enrollment');
            $t->unique(['school_id', 'student_id', 'year_id', 'id'], 'annual_enrollment_scope');
            $t->index(['school_id', 'year_id', 'status', 'id']);
        });

        Schema::create('enrollment_placements', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $t->unsignedBigInteger('enrollment_id');
            $this->target($t, 'placement');
            $t->foreign(['school_id', 'student_id', 'year_id', 'enrollment_id'], 'placement_annual_fk')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->unsignedBigInteger('open_context')->storedAs('case when ends_on is null then enrollment_id else null end');
            $t->string('cause', 20);
            $t->string('year_name_snapshot', 160)->nullable();
            $t->string('class_name_snapshot', 160)->nullable();
            $t->string('section_name_snapshot', 160)->nullable();
            $t->unsignedBigInteger('created_by');
            $this->scopeReference($t, 'created_by', 'users', 'placement_creator_fk');
            $t->unique(['school_id', 'enrollment_id', 'id'], 'placement_enrollment_scope');
            $t->unique(['school_id', 'enrollment_id', 'starts_on'], 'placement_start_unique');
            $t->unique(['school_id', 'open_context'], 'placement_one_open_interval');
            $t->index(['school_id', 'year_id', 'section_id', 'starts_on', 'ends_on'], 'placement_roster_dates');
        });

        Schema::create('student_section_transfers', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('enrollment_id');
            $t->unsignedBigInteger('from_placement_id');
            $t->unsignedBigInteger('to_placement_id');
            $t->foreign(['school_id', 'enrollment_id', 'from_placement_id'], 'transfer_from_scope')
                ->references(['school_id', 'enrollment_id', 'id'])->on('enrollment_placements')->restrictOnDelete();
            $t->foreign(['school_id', 'enrollment_id', 'to_placement_id'], 'transfer_to_scope')
                ->references(['school_id', 'enrollment_id', 'id'])->on('enrollment_placements')->restrictOnDelete();
            $t->date('starts_on');
            $t->text('reason');
            $t->unsignedBigInteger('actor_id');
            $this->scopeReference($t, 'actor_id', 'users', 'transfer_actor_fk');
            $t->unique(['school_id', 'from_placement_id'], 'transfer_source_once');
            $t->unique(['school_id', 'to_placement_id'], 'transfer_destination_once');
        });

        Schema::create('student_status_history', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $this->scopeReference($t, 'student_id', 'students', 'student_history_student_fk');
            $t->unsignedBigInteger('year_id')->nullable();
            $t->unsignedBigInteger('enrollment_id')->nullable();
            $t->foreign(['school_id', 'student_id', 'year_id', 'enrollment_id'], 'student_history_annual_fk')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            $t->unsignedBigInteger('actor_id');
            $this->scopeReference($t, 'actor_id', 'users', 'student_history_actor_fk');
            $t->string('from_status', 16)->nullable();
            $t->string('to_status', 16);
            $t->date('effective_on');
            $t->text('reason')->nullable();
            $t->index(['school_id', 'student_id', 'effective_on', 'id'], 'student_history_dates');
        });

        Schema::create('student_guardians', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_id');
            $this->scopeReference($t, 'student_id', 'students', 'student_guard_link_student_fk');
            $t->unsignedBigInteger('guardian_id');
            $this->scopeReference($t, 'guardian_id', 'guardians', 'student_guard_link_guardian_fk');
            $t->string('relationship', 48);
            $t->boolean('is_primary')->default(false);
            $t->boolean('can_pick_up')->default(false);
            $t->text('notes')->nullable();
            $t->string('verification_status', 16)->default('unverified');
            $t->timestamp('verified_at')->nullable();
            $t->unique(['school_id', 'student_id', 'guardian_id'], 'one_student_guardian_pair');
            $t->index(['school_id', 'guardian_id', 'verification_status', 'student_id'], 'guardian_children_lookup');
        });

        Schema::create('guardian_verifications', function (Blueprint $t): void {
            $this->scoped($t);
            $t->unsignedBigInteger('student_guardian_id');
            $this->scopeReference($t, 'student_guardian_id', 'student_guardians', 'guard_decision_link_fk');
            $t->unsignedBigInteger('actor_id');
            $this->scopeReference($t, 'actor_id', 'users', 'guard_decision_actor_fk');
            $t->unsignedInteger('decision_version');
            $t->string('decision', 16);
            $t->string('method', 32)->nullable();
            $t->text('reason');
            $t->unique(['school_id', 'student_guardian_id', 'decision_version'], 'guard_decision_one_version');
        });
    }

    public function down(): void
    {
        foreach (['guardian_verifications', 'student_guardians', 'student_status_history', 'student_section_transfers',
            'enrollment_placements', 'enrollments', 'students', 'admission_application_guardians',
            'admission_applications', 'guardians', 'admission_enquiries', 'school_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function scoped(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->restrictOnDelete();
        $table->unique(['school_id', 'id']);
        $table->timestamps();
    }

    private function scopeReference(Blueprint $table, string $field, string $target, string $key): void
    {
        $table->foreign(['school_id', $field], $key)->references(['school_id', 'id'])->on($target)->restrictOnDelete();
    }

    private function target(Blueprint $table, string $key): void
    {
        $table->unsignedBigInteger('year_id');
        $table->unsignedBigInteger('year_class_id');
        $table->unsignedBigInteger('section_id');
        $table->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], $key.'_section_scope')
            ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
    }
};
