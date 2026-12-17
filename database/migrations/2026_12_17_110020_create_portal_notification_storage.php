<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

    private static function user(Blueprint $t): void
    {
        $t->unsignedBigInteger('user_id');
        $t->foreign(['school_id', 'user_id'], $t->getTable().'_user_scope')
            ->references(['school_id', 'id'])->on('users')->restrictOnDelete();
    }

    public function up(): void
    {
        Schema::create('portal_notification_preferences', function (Blueprint $t): void {
            self::school($t);
            self::user($t);
            $t->boolean('in_app')->default(true);
            $t->unique(['school_id', 'user_id']);
        });
        Schema::create('portal_notification_templates', function (Blueprint $t): void {
            self::school($t);
            $t->string('type', 40);
            $t->string('heading', 160);
            $t->string('body', 800);
            $t->unique(['school_id', 'type']);
        });
        Schema::create('portal_notification_events', function (Blueprint $t): void {
            self::school($t);
            $t->string('type', 40);
            $t->unsignedBigInteger('subject_id');
            $t->string('heading_template', 160);
            $t->string('body_template', 800);
            $t->string('status', 18)->default('pending');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('last_failure_code', 40)->nullable();
            $t->timestamp('available_at');
            $t->timestamp('completed_at')->nullable();
            $t->unique(['school_id', 'type', 'subject_id'], 'portal_event_once');
            $t->index(['status', 'available_at', 'id'], 'portal_event_due');
        });
        Schema::create('portal_notification_reads', function (Blueprint $t): void {
            self::school($t);
            self::user($t);
            $t->unsignedBigInteger('event_id');
            $t->foreign(['school_id', 'event_id'], 'portal_event_read_scope')
                ->references(['school_id', 'id'])->on('portal_notification_events')->restrictOnDelete();
            $t->unique(['school_id', 'user_id', 'event_id'], 'portal_notification_read_once');
        });
        Schema::create('portal_notification_attempts', function (Blueprint $t): void {
            self::school($t);
            $t->unsignedBigInteger('event_id');
            $t->foreign(['school_id', 'event_id'], 'portal_event_attempt_scope')
                ->references(['school_id', 'id'])->on('portal_notification_events')->restrictOnDelete();
            $t->unsignedTinyInteger('sequence');
            $t->string('status', 18);
            $t->string('failure_code', 40)->nullable();
            $t->unique(['school_id', 'event_id', 'sequence'], 'portal_event_attempt_once');
        });
    }

    public function down(): void
    {
        foreach (['portal_notification_attempts', 'portal_notification_reads', 'portal_notification_events',
            'portal_notification_templates', 'portal_notification_preferences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
