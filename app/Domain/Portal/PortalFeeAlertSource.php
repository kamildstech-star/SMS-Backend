<?php

namespace App\Domain\Portal;

use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalFeeAlertSource
{
    public const TYPE = 'fee.reminder';

    private const CATCH_UP_DAYS = 7;

    /**
     * Take at most one bounded batch across schools. Already queued invoices do not
     * consume the batch, so consecutive runs make progress even after an outage.
     *
     * @return iterable<array{school_id:int,type:string,subject_id:int,student_id:int}>
     */
    public static function candidates(string $cutoff, int $limit = 100): iterable
    {
        $remaining = max(1, min(500, $limit));
        $started = CarbonImmutable::parse($cutoff, config('app.timezone', 'UTC'));
        if ($started->isFuture()) {
            return;
        }

        foreach (School::query()->with('settings')->lazyById(100) as $school) {
            $timezone = $school->settings?->timezone ?? 'Asia/Karachi';
            [$first, $last] = self::dates($timezone);
            $first = max($first, $started->setTimezone($timezone)->toDateString());
            $rows = self::due((int) $school->id, $first, $last)
                ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                    ->from('portal_notification_events as event')
                    ->whereColumn('event.school_id', 'invoice.school_id')
                    ->whereColumn('event.subject_id', 'invoice.id')
                    ->where('event.type', self::TYPE))
                ->orderBy('invoice.due_on')->orderBy('invoice.id')->limit($remaining)
                ->get(['invoice.id', 'invoice.student_id']);

            foreach ($rows as $row) {
                yield ['school_id' => (int) $school->id, 'type' => self::TYPE,
                    'subject_id' => (int) $row->id, 'student_id' => (int) $row->student_id];
                if (--$remaining === 0) {
                    return;
                }
            }
        }
    }

    public static function visible(object $event): bool
    {
        if ($event->type !== self::TYPE || $event->student_id === null) {
            return false;
        }

        $timezone = DB::table('school_settings')->where('school_id', $event->school_id)
            ->value('timezone') ?? 'Asia/Karachi';
        [$first, $last] = self::dates($timezone);

        return self::due((int) $event->school_id, $first, $last)
            ->where('invoice.id', $event->subject_id)->where('invoice.student_id', $event->student_id)
            ->exists();
    }

    /** @return array{string,string} */
    private static function dates(string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return [$today->subDays(self::CATCH_UP_DAYS - 1)->toDateString(), $today->toDateString()];
    }

    private static function due(int $schoolId, string $firstDay, string $lastDay): Builder
    {
        return DB::table('fee_invoices as invoice')->where('invoice.school_id', $schoolId)
            ->whereBetween('invoice.due_on', [$firstDay, $lastDay])->where('invoice.balance_paisa', '>', 0)
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('students as student')
                ->whereColumn('student.school_id', 'invoice.school_id')->whereColumn('student.id', 'invoice.student_id')
                ->where('student.status', 'active'));
    }
}
