<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function own(Blueprint $t, string $column, string $table): void
    {
        $t->unsignedBigInteger($column);
        $t->foreign(['school_id', $column], $t->getTable().'_'.$column.'_scope')
            ->references(['school_id', 'id'])->on($table)->restrictOnDelete();
    }

    private function base(Blueprint $t): void
    {
        $t->id();
        $t->foreignId('school_id')->constrained()->restrictOnDelete();
        $t->unique(['school_id', 'id']);
        $t->timestamps();
    }

    public function up(): void
    {
        Schema::create('portal_homework_uploads', function (Blueprint $t): void {
            $this->base($t);
            $t->unsignedBigInteger('homework_id');
            $t->unsignedBigInteger('student_id');
            $t->foreign(['school_id', 'homework_id', 'student_id'], 'portal_upload_frozen_receipt')
                ->references(['school_id', 'homework_id', 'student_id'])->on('homework_receipts')->restrictOnDelete();
            $this->own($t, 'submitted_by', 'users');
            $t->string('key', 120)->unique();
            $t->string('name', 125);
            $t->string('mime', 64);
            $t->unsignedInteger('size');
            $t->char('digest', 64);
            $t->unique(['school_id', 'homework_id', 'student_id'], 'portal_one_upload_per_pupil');
        });

        Schema::create('portal_care_requests', function (Blueprint $t): void {
            $this->base($t);
            $this->own($t, 'student_id', 'students');
            $this->own($t, 'requested_by', 'users');
            $t->string('kind', 12);
            $t->string('subject', 140);
            $t->string('message', 1500);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('status', 12)->default('pending');
            $t->string('staff_response', 1500)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->index(['school_id', 'requested_by', 'student_id'], 'portal_care_owner_pupil');
            $t->index(['school_id', 'status', 'kind'], 'portal_care_staff_queue');
        });

        Schema::create('portal_announcements', function (Blueprint $t): void {
            $this->base($t);
            $this->own($t, 'created_by', 'users');
            $t->string('title', 140);
            $t->text('body');
            $t->string('audience', 8);
            $t->unsignedBigInteger('section_id')->nullable();
            $t->foreign(['school_id', 'section_id'], 'portal_announcement_section_scope')->references(['school_id', 'id'])->on('sections')->restrictOnDelete();
            $t->dateTime('published_at');
            $t->index(['school_id', 'audience', 'section_id', 'published_at'], 'portal_announcement_inbox');
        });

    }

    public function down(): void
    {
        if (DB::table('portal_homework_uploads')->exists() || DB::table('portal_care_requests')->exists() || DB::table('portal_announcements')->exists()) {
            throw new LogicException('The portal contains history; do not remove access and engagement tables through an in-use schema rollback.');
        }

        foreach (['portal_announcements', 'portal_care_requests', 'portal_homework_uploads'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
