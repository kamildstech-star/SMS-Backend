<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_notification_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('student_id')->nullable();
            $table->index(['school_id', 'status', 'student_id', 'id'], 'portal_alert_target');
        });
        Schema::table('fee_invoices', function (Blueprint $table): void {
            $table->index(['school_id', 'due_on', 'id'], 'fee_alert_due');
        });
        Schema::table('homework_receipts', function (Blueprint $table): void {
            $table->index(['created_at', 'id'], 'homework_alert_discovery');
        });
        Schema::table('exam_results', function (Blueprint $table): void {
            $table->index(['created_at', 'id'], 'result_alert_discovery');
        });
        Schema::table('student_attendance_notification_events', function (Blueprint $table): void {
            $table->index(['created_at', 'id'], 'absence_alert_discovery');
        });
        Schema::create('portal_alert_rollout', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('starts_at');
        });
        DB::table('portal_alert_rollout')->insert(['id' => 1, 'starts_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('portal_notification_events')->whereNotNull('student_id')->exists()) {
            throw new RuntimeException('Restore a verified backup instead of removing existing portal alert targets.');
        }
        Schema::dropIfExists('portal_alert_rollout');
        Schema::table('student_attendance_notification_events', function (Blueprint $table): void {
            $table->dropIndex('absence_alert_discovery');
        });
        Schema::table('exam_results', function (Blueprint $table): void {
            $table->dropIndex('result_alert_discovery');
        });
        Schema::table('homework_receipts', function (Blueprint $table): void {
            $table->dropIndex('homework_alert_discovery');
        });
        Schema::table('fee_invoices', function (Blueprint $table): void {
            $table->dropIndex('fee_alert_due');
        });
        Schema::table('portal_notification_events', function (Blueprint $table): void {
            $table->dropIndex('portal_alert_target');
            $table->dropColumn('student_id');
        });
    }
};
