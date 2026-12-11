<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_attendance_notification_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('record_id');
            $table->unsignedInteger('record_version');
            $table->string('event_type', 32);
            $table->string('state', 16)->default('pending');
            $table->timestamp('created_at');
            $table->foreign(['school_id', 'session_id'], 'attendance_events_session_fk')
                ->references(['school_id', 'id'])->on('attendance_sessions')->restrictOnDelete();
            $table->foreign(['school_id', 'session_id', 'record_id'], 'attendance_events_record_fk')
                ->references(['school_id', 'session_id', 'id'])->on('student_attendance_records')->restrictOnDelete();
            $table->unique(['school_id', 'record_id', 'record_version', 'event_type'], 'attendance_event_once');
            $table->index(['state', 'created_at'], 'attendance_event_queue');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_attendance_notification_events');
    }
};
