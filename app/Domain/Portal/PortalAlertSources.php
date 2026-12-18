<?php

namespace App\Domain\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PortalAlertSources
{
    private const COPY = [
        'absence.recorded' => ['Attendance notice', 'An absence was recorded. Open Attendance for the official record.'],
        'absence.corrected' => ['Attendance updated', 'An earlier absence was corrected. Open Attendance for the official record.'],
        'homework.published' => ['Homework published', 'A homework assignment is available. Open Homework for instructions.'],
        'result.published' => ['Exam result published', 'An exam result is available. Open Results for the published report.'],
        'fee.reminder' => ['Fee payment reminder', 'An invoice has an outstanding balance. Open Fees for details.'],
    ];

    public static function discover(int $limit): void
    {
        $cutoff = DB::table('portal_alert_rollout')->where('id', 1)->value('starts_at');
        if ($cutoff === null) {
            return;
        }
        foreach ([PortalAttendanceAlertSource::class, PortalAcademicAlertSource::class, PortalFeeAlertSource::class] as $source) {
            try {
                $rows = [];
                $now = now();
                foreach ($source::candidates($cutoff, $limit) as $candidate) {
                    [$title, $body] = self::COPY[$candidate['type']];
                    $rows[] = $candidate + [
                        'heading_template' => $title, 'body_template' => $body, 'status' => 'pending', 'attempts' => 0,
                        'available_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                if ($rows !== []) {
                    DB::table('portal_notification_events')->insertOrIgnore($rows);
                }
            } catch (Throwable) {
                // Discovery runs after source transactions. No SQL, payloads, or children are logged.
                Log::warning('Portal alert discovery failed; the next scheduled pass will retry.', ['source' => $source]);
            }
        }
    }

    public static function visible(object $event): bool
    {
        if ($event->student_id === null) {
            return false;
        }

        return match ($event->type) {
            'absence.recorded', 'absence.corrected' => PortalAttendanceAlertSource::visible($event),
            'homework.published', 'result.published' => PortalAcademicAlertSource::visible($event),
            'fee.reminder' => PortalFeeAlertSource::visible($event),
            default => false,
        };
    }
}
