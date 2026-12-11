<?php

namespace App\Domain\Attendance;

use Illuminate\Support\Facades\DB;

final class AttendanceEvents
{
    /** Called from an official attendance write transaction, never delivers an external alert. */
    public static function record(int $school, int $session, int $record, int $revision, string $type): void
    {
        if (! in_array($type, ['absence.recorded', 'absence.corrected'], true)) {
            throw new \InvalidArgumentException('Unsupported attendance event.');
        }
        DB::table('student_attendance_notification_events')->insertOrIgnore([
            'school_id' => $school, 'session_id' => $session, 'record_id' => $record,
            'record_version' => $revision, 'event_type' => $type, 'state' => 'pending', 'created_at' => now(),
        ]);
    }
}
