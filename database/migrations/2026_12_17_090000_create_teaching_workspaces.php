<?php

use App\Domain\Teaching\TeachingAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private static function school(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->unique(['school_id', 'id']);
        $t->timestamps();
    }

    private static function owned(Blueprint $t, string $column, string $table): void
    {
        $t->unsignedBigInteger($column);
        $t->foreign(['school_id', $column], $t->getTable().'_'.$column.'_scope')->references(['school_id', 'id'])->on($table)->restrictOnDelete();
    }

    private static function context(Blueprint $t): void
    {
        self::owned($t, 'year_id', 'academic_years');
        self::owned($t, 'year_class_id', 'year_classes');
        $t->unsignedBigInteger('section_id');
        $t->foreign(['school_id', 'year_id', 'year_class_id', 'section_id'], $t->getTable().'_section_scope')
            ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('sections')->restrictOnDelete();
        $t->unsignedBigInteger('class_subject_id');
        $t->foreign(['school_id', 'year_id', 'year_class_id', 'class_subject_id'], $t->getTable().'_subject_scope')
            ->references(['school_id', 'year_id', 'year_class_id', 'id'])->on('class_subjects')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('teaching_rooms', function (Blueprint $t): void {
            self::school($t);
            $t->string('code', 24);
            $t->string('name', 100);
            $t->boolean('is_active')->default(true);
            $t->unique(['school_id', 'code']);
        });
        Schema::create('teaching_periods', function (Blueprint $t): void {
            self::school($t);
            $t->string('name', 100);
            $t->time('starts_at');
            $t->time('ends_at');
            $t->boolean('is_break')->default(false);
            $t->boolean('is_active')->default(true);
        });
        Schema::create('teaching_slots', function (Blueprint $t): void {
            self::school($t);
            self::context($t);
            self::owned($t, 'teacher_id', 'staff');
            self::owned($t, 'room_id', 'teaching_rooms');
            self::owned($t, 'period_id', 'teaching_periods');
            $t->unsignedTinyInteger('weekday');
            $t->unsignedInteger('version')->default(1);
            $t->index(['school_id', 'weekday', 'year_id'], 'teaching_slot_weekday');
        });
        Schema::create('teaching_substitutions', function (Blueprint $t): void {
            self::school($t);
            self::owned($t, 'slot_id', 'teaching_slots');
            self::owned($t, 'teacher_id', 'staff');
            $t->date('on');
            $t->string('reason', 500);
            $t->unique(['school_id', 'slot_id', 'on'], 'teaching_substitution_occurrence');
            $t->index(['school_id', 'on', 'teacher_id'], 'teaching_substitution_teacher');
        });
        Schema::create('homework_assignments', function (Blueprint $t): void {
            self::school($t);
            self::context($t);
            self::owned($t, 'created_by', 'users');
            $t->string('title', 140);
            $t->text('instructions');
            $t->date('due_on');
            $t->string('status', 12)->default('draft');
            $t->date('published_on')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->index(['school_id', 'year_id', 'section_id', 'status'], 'homework_list_scope');
            $t->unique(['school_id', 'year_id', 'id'], 'homework_year_scope');
        });
        Schema::create('homework_attachments', function (Blueprint $t): void {
            self::school($t);
            self::owned($t, 'homework_id', 'homework_assignments');
            $t->string('name', 160);
            $t->string('key', 160)->unique();
            $t->string('mime', 64);
            $t->unsignedInteger('size');
        });
        Schema::create('homework_receipts', function (Blueprint $t): void {
            self::school($t);
            $t->unsignedBigInteger('year_id');
            $t->unsignedBigInteger('homework_id');
            $t->foreign(['school_id', 'year_id', 'homework_id'], 'homework_receipt_assignment_scope')
                ->references(['school_id', 'year_id', 'id'])->on('homework_assignments')->restrictOnDelete();
            self::owned($t, 'student_id', 'students');
            $t->unsignedBigInteger('enrollment_id');
            $t->foreign(['school_id', 'student_id', 'year_id', 'enrollment_id'], 'homework_receipt_enrollment_scope')
                ->references(['school_id', 'student_id', 'year_id', 'id'])->on('enrollments')->restrictOnDelete();
            self::owned($t, 'recorded_by', 'users');
            $t->date('received_on')->nullable();
            $t->unsignedTinyInteger('score')->nullable();
            $t->string('feedback', 1500)->nullable();
            $t->unique(['school_id', 'homework_id', 'student_id'], 'homework_one_student_receipt');
        });
        DB::transaction(function (): void {
            foreach (TeachingAccess::PERMISSIONS as $name => $label) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
            }
            $ids = DB::table('permissions')->whereIn('name', array_keys(TeachingAccess::PERMISSIONS))->pluck('id');
            DB::table('roles')->where('slug', 'school-admin')->where('is_system', true)->chunkById(100, function ($roles) use ($ids): void {
                foreach ($roles as $role) {
                    DB::table('permission_role')->insertOrIgnore($ids->map(fn ($id) => ['role_id' => $role->id, 'permission_id' => $id])->all());
                }
            });
        }, 3);
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(TeachingAccess::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        foreach (['homework_receipts', 'homework_attachments', 'homework_assignments', 'teaching_substitutions', 'teaching_slots', 'teaching_periods', 'teaching_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
