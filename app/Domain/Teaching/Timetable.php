<?php

namespace App\Domain\Teaching;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Timetable
{
    public function __construct(private readonly AccessAdministration $writes) {}

    private function calendar(array $query): array
    {
        return StudentData::validate($query, [
            'year_id' => ['integer', 'min:1'], 'on' => ['date_format:Y-m-d'],
        ]);
    }

    public function options(User $actor, array $query): array
    {
        abort_unless($actor->allows('timetable.view') || $actor->allows('homework.view') || $actor->allows('teacher_workspace.view'), 403);
        $d = $this->calendar($query);
        $school = (int) $actor->school_id;
        $today = TeachingAccess::today($actor->school);
        $on = $d['on'] ?? $today;
        $current = TeachingAccess::current($school);
        $year = $d['year_id'] ?? $current;
        if ($year !== null) {
            StudentData::find('academic_years', $school, $year);
        }
        $allTime = $actor->allows('timetable.manage');
        $all = $allTime || $actor->allows('homework.all');
        $assignments = TeachingAccess::on(TeachingAccess::assignments($school)->where('st.user_id', $actor->id)->where('ta.year_id', $year), $on);
        $sections = TeachingAccess::sections($school)->where('s.year_id', $year)
            ->when(! $all, fn (Builder $q) => $q->whereIn('s.id', (clone $assignments)->select('ta.section_id')))
            ->orderBy('c.name')->orderBy('s.name')->get(['s.id', 's.year_class_id', 'c.name as class_name', 's.name']);
        $courses = TeachingAccess::courses($school)->where('cs.year_id', $year)
            ->when(! $all, fn (Builder $q) => $q->whereIn('cs.id', (clone $assignments)->where('ta.role', 'subject')->select('ta.class_subject_id')))
            ->orderBy('sub.name')->get(['cs.id', 'cs.year_class_id', 'sub.name']);
        $teachers = $allTime ? StudentData::scoped('staff', $school)->where('is_active', true)->where('is_teaching_eligible', true)
            ->orderBy('name')->orderBy('id')->get(['id', 'name']) : [];
        $years = StudentData::scoped('academic_years', $school)->orderByDesc('starts_on')->get(['id', 'name', 'starts_on', 'ends_on', 'status']);
        $rooms = $allTime ? StudentData::scoped('teaching_rooms', $school)->orderBy('name')->get() : collect();
        $periods = $allTime ? StudentData::scoped('teaching_periods', $school)->orderBy('starts_at')->get() : collect();

        return [
            'today' => $today, 'year_id' => $year, 'current_year_id' => $current,
            'years' => $years->map(fn ($r) => StudentData::fields($r, ['id', 'name', 'starts_on', 'ends_on', 'status'])),
            'sections' => $sections->map(fn ($r) => StudentData::fields($r, ['id', 'name', 'year_class_id', 'class_name'])),
            'courses' => $courses->map(fn ($r) => StudentData::fields($r, ['id', 'name', 'year_class_id'])),
            'teachers' => $teachers,
            'rooms' => $rooms->map(fn ($r) => $this->resource($r, false)),
            'periods' => $periods->map(fn ($r) => $this->resource($r, true)),
        ];
    }

    public function list(User $actor, array $query, bool $teacherWorkspace = false): array
    {
        TeachingAccess::require($actor, $teacherWorkspace ? 'teacher_workspace.view' : 'timetable.view');
        $d = StudentData::validate($query, [
            'year_id' => ['integer', 'min:1'], 'on' => ['date_format:Y-m-d'],
            'section_id' => ['integer', 'min:1'], 'teacher_id' => ['integer', 'min:1'],
        ]);
        $school = (int) $actor->school_id;
        $year = $d['year_id'] ?? TeachingAccess::current($school);
        if ($year === null) {
            return [];
        }
        $academicYear = StudentData::find('academic_years', $school, $year);
        $on = $d['on'] ?? TeachingAccess::today($actor->school);
        $monday = CarbonImmutable::parse($on)->startOfWeek(CarbonImmutable::MONDAY);
        $last = $monday->addDays(6)->toDateString();
        $all = ! $teacherWorkspace && $actor->allows('timetable.manage');
        $staffId = $all ? null : StudentData::scoped('staff', $school)
            ->where('user_id', $actor->id)->where('is_active', true)->where('is_teaching_eligible', true)->value('id');
        if (! $all && $staffId === null) {
            return [];
        }
        $substitutions = DB::table('teaching_substitutions as su')
            ->join('staff as st', fn ($j) => $j->on('st.school_id', '=', 'su.school_id')->on('st.id', '=', 'su.teacher_id'))
            ->where('su.school_id', $school)->whereBetween('su.on', [$monday->toDateString(), $last])
            ->select(['su.id', 'su.slot_id', 'su.on', 'su.teacher_id', 'su.reason', 'st.name as teacher_name']);
        $rows = $this->during($this->rows($school)->where('sl.year_id', $year), $monday->toDateString(), $monday->addWeek()->toDateString())
            ->leftJoinSub($substitutions, 'replacement', fn ($j) => $j->on('replacement.slot_id', '=', 'sl.id'))
            ->addSelect(['replacement.id as replacement_id', 'replacement.on as replacement_on',
                'replacement.teacher_id as replacement_teacher_id', 'replacement.teacher_name as replacement_teacher_name',
                'replacement.reason as replacement_reason'])
            ->when(isset($d['section_id']), fn ($q) => $q->where('sl.section_id', $d['section_id']))
            ->when(isset($d['teacher_id']), fn ($q) => $q->whereRaw('COALESCE(replacement.teacher_id, sl.teacher_id) = ?', [$d['teacher_id']]))
            ->when(! $all, fn ($q) => $q->whereRaw('COALESCE(replacement.teacher_id, sl.teacher_id) = ?', [$staffId]))
            ->orderBy('sl.weekday')->orderBy('pe.starts_at')->orderBy('sl.id')->limit(1001)->get();
        abort_if($rows->count() > 1000, 422, 'Select a section or teacher to narrow this timetable.');
        $holidays = DB::table('school_holidays')->where('school_id', $school)->where('year_id', $year)
            ->where('kind', 'holiday')->where('is_active', true)->where('starts_on', '<=', $last)->where('ends_on', '>', $monday->toDateString())->get(['starts_on', 'ends_on']);

        $dated = $all ? collect() : TeachingAccess::assignments($school)->where('ta.staff_id', $staffId)
            ->where('ta.year_id', $year)->where('ta.role', 'subject')->where('ta.starts_on', '<=', $last)
            ->where(fn ($q) => $q->whereNull('ta.ends_on')->orWhere('ta.ends_on', '>', $monday->toDateString()))
            ->get(['ta.section_id', 'ta.class_subject_id', 'ta.starts_on', 'ta.ends_on'])
            ->groupBy(fn ($r) => $r->section_id.':'.$r->class_subject_id);

        return $rows->map(function ($r) use ($monday, $academicYear, $holidays, $all, $dated) {
            $date = $monday->addDays((int) $r->weekday - 1)->toDateString();
            if ($date < max($academicYear->starts_on, $r->effective_from ?? $academicYear->starts_on)
                || $date >= min($academicYear->ends_on, $r->effective_until ?? $academicYear->ends_on)
                || $holidays->contains(fn ($h) => $h->starts_on <= $date && $h->ends_on > $date)) {
                return null;
            }

            if (! $all && ! isset($r->replacement_id)) {
                $assignments = $dated->get($r->section_id.':'.$r->class_subject_id, collect());
                if (! $assignments->contains(fn ($a) => $a->starts_on <= $date && ($a->ends_on === null || $a->ends_on > $date))) {
                    return null;
                }
            }

            return $this->projectSlot($r) + ['occurrence_on' => $date];
        })->filter()->values()->all();
    }

    public function saveResource(User $actor, bool $period, ?int $id, array $input): array
    {
        TeachingAccess::require($actor, 'timetable.view', 'timetable.manage');
        $d = StudentData::validate($input, $period ? [
            'name' => ['required', 'string', 'max:100'], 'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i'], 'is_break' => ['boolean'], 'is_active' => ['boolean'],
        ] : [
            'code' => ['required', 'string', 'max:24', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'name' => ['required', 'string', 'max:100'], 'is_active' => ['boolean'],
        ], $id !== null);

        return $this->writes->write($actor, function (School $school, User $current) use ($period, $id, $d) {
            TeachingAccess::require($current, 'timetable.view', 'timetable.manage');
            $table = $period ? 'teaching_periods' : 'teaching_rooms';
            $old = $id === null ? null : StudentData::find($table, $school->id, $id);
            $fields = $d + ($period ? [
                'starts_at' => $old?->starts_at, 'ends_at' => $old?->ends_at,
                'is_break' => (bool) ($old?->is_break ?? false),
            ] : ['code' => $old?->code]) + ['name' => $old?->name, 'is_active' => (bool) ($old?->is_active ?? true)];
            $fields['name'] = trim($fields['name']);
            StudentData::require($fields['name'] !== '', 'name', 'Enter a name.');
            if ($period) {
                $fields['starts_at'] = $this->sqlTime($fields['starts_at']);
                $fields['ends_at'] = $this->sqlTime($fields['ends_at']);
                StudentData::require($fields['ends_at'] > $fields['starts_at'], 'ends_at', 'End time must follow start time.');
            } else {
                $fields['code'] = strtoupper($fields['code']);
                $exists = StudentData::scoped($table, $school->id)->where('code', $fields['code'])
                    ->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists();
                StudentData::require(! $exists, 'code', 'This room code is already in use.');
            }
            if ($old !== null) {
                $inUse = StudentData::scoped('teaching_slots', $school->id)->where($period ? 'period_id' : 'room_id', $id)->exists();
                $materialChange = ! $fields['is_active'] || ($period && (
                    $this->sqlTime($old->starts_at) !== $fields['starts_at'] || $this->sqlTime($old->ends_at) !== $fields['ends_at']
                    || (bool) $old->is_break !== (bool) $fields['is_break']));
                abort_if($inUse && $materialChange, 409, 'Move existing lessons before changing or deactivating this resource.');
                StudentData::update($table, $school->id, $id, $fields);
            } else {
                $id = StudentData::insert($table, $school->id, $fields);
            }
            if ($period && $fields['is_active']) {
                $blocked = StudentData::scoped($table, $school->id)->where('id', '!=', $id)->where('is_active', true)
                    ->where('starts_at', '<', $fields['ends_at'])->where('ends_at', '>', $fields['starts_at'])
                    ->when(! $fields['is_break'], fn ($q) => $q->where('is_break', true))->exists();
                StudentData::require(! $blocked, 'starts_at', 'An active break cannot overlap another active period.');
            }
            Audit::record($school->id, $current->id, 'timetable.resource.saved', $table, $id);

            return $this->resource(StudentData::find($table, $school->id, $id), $period);
        });
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        TeachingAccess::require($actor, 'timetable.view', 'timetable.manage');
        $rules = [
            'year_id' => StudentData::id(), 'section_id' => StudentData::id(), 'class_subject_id' => StudentData::id(),
            'teacher_id' => StudentData::id(), 'room_id' => StudentData::id(), 'period_id' => StudentData::id(),
            'weekday' => ['required', 'integer', 'between:1,7'],
        ];
        $d = StudentData::validate($input, ($id === null ? $rules : array_map(fn ($r) => ['sometimes', ...$r], $rules)
            + ['expected_version' => StudentData::id()]) + ['effective_on' => ['date_format:Y-m-d']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d) {
            TeachingAccess::require($current, 'timetable.view', 'timetable.manage');
            $old = $id === null ? null : $this->editable($school->id, $id, $d['expected_version']);
            $fields = array_diff_key($d, ['expected_version' => true, 'effective_on' => true]) + ($old ? StudentData::fields($old, [
                'year_id', 'section_id', 'class_subject_id', 'teacher_id', 'room_id', 'period_id', 'weekday',
            ]) : []);
            $section = TeachingAccess::context($school->id, $fields);
            $year = StudentData::find('academic_years', $school->id, $fields['year_id']);
            StudentData::require($old === null || (int) $old->year_id === (int) $year->id, 'year_id', 'Create a separate lesson in another academic year.');
            [$from, $until, $oldStart] = $this->effectiveDates($school, $year, $old, $d['effective_on'] ?? null);
            if ($old !== null) {
                $this->requireNoFutureCover($school->id, $id, $from);
            }
            $period = StudentData::find('teaching_periods', $school->id, $fields['period_id']);
            $room = StudentData::find('teaching_rooms', $school->id, $fields['room_id']);
            StudentData::require((bool) $period->is_active && ! $period->is_break, 'period_id', 'Use an active teaching period, not a break.');
            StudentData::require((bool) $room->is_active, 'room_id', 'Select an active room.');
            $first = $this->firstOccurrence($from, $fields['weekday']);
            StudentData::require($first < $until, 'effective_on', 'This date range has no occurrence of the selected weekday.');
            $assigned = TeachingAccess::on(TeachingAccess::assignments($school->id)->where('ta.year_id', $year->id)
                ->where('ta.section_id', $section->id)->where('ta.class_subject_id', $fields['class_subject_id'])
                ->where('ta.staff_id', $fields['teacher_id'])->where('ta.role', 'subject'), $first)->exists();
            StudentData::require($assigned, 'teacher_id', 'Select an active teacher assigned to this section and subject on the first occurrence.');
            $starts = $this->sqlTime($period->starts_at);
            $ends = $this->sqlTime($period->ends_at);
            $overlaps = $this->during($this->rows($school->id), $from, $until)->where('sl.weekday', $fields['weekday'])
                ->where('pe.starts_at', '<', $ends)->where('pe.ends_at', '>', $starts)
                ->when($id !== null, fn ($q) => $q->where('sl.id', '!=', $id));
            $collisions = (clone $overlaps)->where(fn ($q) => $q->where('sl.teacher_id', $fields['teacher_id'])
                ->orWhere('sl.room_id', $room->id)->orWhere('sl.section_id', $section->id))->get();
            foreach ($collisions as $existing) {
                $first = $this->firstOccurrence(max($from, $existing->year_start, $existing->effective_from ?? $existing->year_start), $fields['weekday']);
                abort_if($first < min($until, $existing->year_end, $existing->effective_until ?? $existing->year_end), 409,
                    'Teacher, room or section already has an overlapping lesson.');
            }
            $hasSub = $overlaps->join('teaching_substitutions as su', fn ($j) => $j->on('su.school_id', '=', 'sl.school_id')->on('su.slot_id', '=', 'sl.id'))
                ->where('su.teacher_id', $fields['teacher_id'])->where('su.on', '>=', $from)->where('su.on', '<', $until)->exists();
            abort_if($hasSub, 409, 'The teacher already covers an overlapping dated lesson.');
            $fields['year_class_id'] = (int) $section->year_class_id;
            $fields['effective_from'] = $from;
            $replaces = null;
            if ($old === null) {
                $id = StudentData::insert('teaching_slots', $school->id, $fields);
            } elseif ($from > $oldStart) {
                $replaces = $id;
                StudentData::update('teaching_slots', $school->id, $id, ['effective_until' => $from, 'version' => $old->version + 1]);
                $id = StudentData::insert('teaching_slots', $school->id, $fields + ['effective_until' => $old->effective_until]);
            } else {
                StudentData::update('teaching_slots', $school->id, $id, $fields + ['version' => $old->version + 1]);
            }
            Audit::record($school->id, $current->id, 'timetable.lesson.saved', 'teaching_slots', $id,
                ['effective_from' => $from, 'replaces_slot_id' => $replaces]);

            return $this->projectSlot($this->rows($school->id)->where('sl.id', $id)->firstOrFail());
        });
    }

    public function delete(User $actor, int $id, array $input): void
    {
        TeachingAccess::require($actor, 'timetable.view', 'timetable.manage');
        $d = StudentData::validate($input, ['expected_version' => StudentData::id(), 'effective_on' => ['date_format:Y-m-d']]);
        $this->writes->write($actor, function (School $school, User $current) use ($id, $d): void {
            TeachingAccess::require($current, 'timetable.view', 'timetable.manage');
            $slot = $this->editable($school->id, $id, $d['expected_version']);
            $year = StudentData::find('academic_years', $school->id, $slot->year_id);
            [$from, , $oldStart] = $this->effectiveDates($school, $year, $slot, $d['effective_on'] ?? null);
            $this->requireNoFutureCover($school->id, $id, $from);
            if ($from > $oldStart) {
                StudentData::update('teaching_slots', $school->id, $id, ['effective_until' => $from, 'version' => $slot->version + 1]);
            } else {
                StudentData::scoped('teaching_slots', $school->id)->where('id', $id)->delete();
            }
            Audit::record($school->id, $current->id, 'timetable.lesson.removed', 'teaching_slots', $id, ['effective_on' => $from]);
        });
    }

    public function substitute(User $actor, int $id, array $input, bool $delete): array
    {
        TeachingAccess::require($actor, 'timetable.view', 'timetable.manage');
        $d = StudentData::validate($input, ['on' => StudentData::date(), 'expected_version' => StudentData::id()] + ($delete ? [] : [
            'teacher_id' => StudentData::id(), 'reason' => ['required', 'string', 'max:500'],
        ]));

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d, $delete) {
            TeachingAccess::require($current, 'timetable.view', 'timetable.manage');
            $slot = $this->editable($school->id, $id, $d['expected_version']);
            $year = StudentData::find('academic_years', $school->id, $slot->year_id);
            $on = $d['on'];
            StudentData::require($on >= max(TeachingAccess::today($school), $year->starts_on, $slot->effective_from ?? $year->starts_on)
                && $on < min($year->ends_on, $slot->effective_until ?? $year->ends_on)
                && CarbonImmutable::parse($on)->isoWeekday() === (int) $slot->weekday, 'on', 'Select today or a future occurrence within this lesson version.');
            $holiday = DB::table('school_holidays')->where('school_id', $school->id)->where('year_id', $year->id)
                ->where('is_active', true)->where('kind', 'holiday')->whereDate('starts_on', '<=', $on)->whereDate('ends_on', '>', $on)->exists();
            StudentData::require(! $holiday, 'on', 'No teaching lesson occurs on this holiday.');
            $record = StudentData::scoped('teaching_substitutions', $school->id)->where('slot_id', $id)->where('on', $on);
            $known = $record->first();
            if ($delete && $known === null) {
                abort(404, 'Substitution not found.');
            }
            $teacherId = $delete ? (int) $slot->teacher_id : $d['teacher_id'];
            $teacher = StudentData::find('staff', $school->id, $teacherId);
            StudentData::require((bool) $teacher->is_active && (bool) $teacher->is_teaching_eligible, 'teacher_id', 'Select an active teaching staff member.');
            StudentData::require($delete || $teacherId !== (int) $slot->teacher_id, 'teacher_id', 'Select a different teacher to cover this lesson.');
            $period = StudentData::find('teaching_periods', $school->id, $slot->period_id);
            $conflict = $this->during($this->rows($school->id), $on, CarbonImmutable::parse($on)->addDay()->toDateString())
                ->where('sl.id', '!=', $id)->where('sl.weekday', $slot->weekday)
                ->where('pe.starts_at', '<', $this->sqlTime($period->ends_at))->where('pe.ends_at', '>', $this->sqlTime($period->starts_at))
                ->leftJoin('teaching_substitutions as su', fn ($j) => $j->on('su.school_id', '=', 'sl.school_id')
                    ->on('su.slot_id', '=', 'sl.id')->where('su.on', $on))
                ->whereRaw('COALESCE(su.teacher_id, sl.teacher_id) = ?', [$teacherId])->exists();
            abort_if($conflict, 409, 'The teacher already has an overlapping lesson on this date.');
            if ($delete) {
                $record->delete();
                $replacement = null;
            } else {
                $reason = trim($d['reason']);
                StudentData::require($reason !== '', 'reason', 'Enter a reason for substitution.');
                $fields = ['teacher_id' => $teacherId, 'reason' => $reason];
                if ($known) {
                    StudentData::update('teaching_substitutions', $school->id, $known->id, $fields);
                    $subId = (int) $known->id;
                } else {
                    $subId = StudentData::insert('teaching_substitutions', $school->id, $fields + ['slot_id' => $id, 'on' => $on]);
                }
                $replacement = ['id' => $subId, 'on' => $on, 'teacher_id' => $teacherId, 'teacher_name' => $teacher->name, 'reason' => $reason];
            }
            StudentData::update('teaching_slots', $school->id, $id, ['version' => $slot->version + 1]);
            Audit::record($school->id, $current->id, 'timetable.substitution.'.($delete ? 'removed' : 'saved'), 'teaching_slots', $id, ['on' => $on]);

            return array_replace($this->projectSlot($this->rows($school->id)->where('sl.id', $id)->firstOrFail()), ['substitution' => $replacement]);
        });
    }

    private function editable(int $school, int $id, int $version): object
    {
        $slot = StudentData::find('teaching_slots', $school, $id);
        $year = StudentData::find('academic_years', $school, $slot->year_id);
        abort_if($year->status === 'closed', 409, 'Closed academic years are read-only.');
        abort_if((int) $slot->version !== $version, 409, 'The timetable was changed. Reload before saving.');

        return $slot;
    }

    private function effectiveDates(School $school, object $year, ?object $slot, ?string $requested): array
    {
        $oldStart = max($year->starts_on, $slot?->effective_from ?? $year->starts_on);
        $earliest = max(TeachingAccess::today($school), $oldStart);
        $until = min($year->ends_on, $slot?->effective_until ?? $year->ends_on);
        abort_if($earliest >= $until, 409, 'This lesson version has already ended.');
        $from = $requested ?? $earliest;
        StudentData::require($from >= $earliest && $from < $until, 'effective_on',
            'Choose today or a future date within this lesson version and its academic year.');

        return [$from, $until, $oldStart];
    }

    private function requireNoFutureCover(int $school, int $slot, string $from): void
    {
        abort_if(StudentData::scoped('teaching_substitutions', $school)->where('slot_id', $slot)->where('on', '>=', $from)->exists(),
            409, 'Remove or reschedule future cover on or after the effective date before changing this lesson.');
    }

    private function during(Builder $query, string $from, string $until): Builder
    {
        return $query->where('yr.starts_on', '<', $until)->where('yr.ends_on', '>', $from)
            ->where(fn ($q) => $q->whereNull('sl.effective_from')->orWhere('sl.effective_from', '<', $until))
            ->where(fn ($q) => $q->whereNull('sl.effective_until')->orWhere('sl.effective_until', '>', $from));
    }

    private function firstOccurrence(string $from, int $weekday): string
    {
        $day = CarbonImmutable::parse($from);

        return $day->addDays(($weekday - $day->isoWeekday() + 7) % 7)->toDateString();
    }

    private function rows(int $school): Builder
    {
        return DB::table('teaching_slots as sl')
            ->join('academic_years as yr', fn ($j) => $j->on('yr.school_id', '=', 'sl.school_id')->on('yr.id', '=', 'sl.year_id'))
            ->join('sections as se', fn ($j) => $j->on('se.school_id', '=', 'sl.school_id')->on('se.id', '=', 'sl.section_id'))
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sl.school_id')->on('yc.id', '=', 'sl.year_class_id'))
            ->join('classes as cl', fn ($j) => $j->on('cl.school_id', '=', 'yc.school_id')->on('cl.id', '=', 'yc.class_id'))
            ->join('class_subjects as cs', fn ($j) => $j->on('cs.school_id', '=', 'sl.school_id')->on('cs.id', '=', 'sl.class_subject_id'))
            ->join('subjects as sb', fn ($j) => $j->on('sb.school_id', '=', 'cs.school_id')->on('sb.id', '=', 'cs.subject_id'))
            ->join('staff as st', fn ($j) => $j->on('st.school_id', '=', 'sl.school_id')->on('st.id', '=', 'sl.teacher_id'))
            ->join('teaching_rooms as ro', fn ($j) => $j->on('ro.school_id', '=', 'sl.school_id')->on('ro.id', '=', 'sl.room_id'))
            ->join('teaching_periods as pe', fn ($j) => $j->on('pe.school_id', '=', 'sl.school_id')->on('pe.id', '=', 'sl.period_id'))
            ->where('sl.school_id', $school)->select(['sl.*', 'yr.starts_on as year_start', 'yr.ends_on as year_end', 'se.name as section_name', 'cl.name as class_name',
                'sb.name as subject_name', 'st.name as teacher_name', 'ro.name as room_name', 'pe.name as period_name', 'pe.starts_at', 'pe.ends_at']);
    }

    private function projectSlot(object $r): array
    {
        $replacement = isset($r->replacement_id) ? [
            'id' => (int) $r->replacement_id, 'on' => $r->replacement_on, 'teacher_id' => (int) $r->replacement_teacher_id,
            'teacher_name' => $r->replacement_teacher_name, 'reason' => $r->replacement_reason,
        ] : null;

        return StudentData::fields($r, ['id', 'year_id', 'section_id', 'class_subject_id', 'teacher_id', 'room_id', 'period_id',
            'section_name', 'class_name', 'subject_name', 'teacher_name', 'room_name', 'period_name', 'version']) + [
                'weekday' => (int) $r->weekday, 'starts_at' => substr($r->starts_at, 0, 5), 'ends_at' => substr($r->ends_at, 0, 5),
                'substitution' => $replacement,
                'effective_from' => max($r->year_start, $r->effective_from ?? $r->year_start),
                'effective_until' => $r->effective_until,
            ];
    }

    private function resource(object $r, bool $period): array
    {
        return StudentData::fields($r, ['id', 'name', 'code']) + ['is_active' => (bool) $r->is_active] + ($period ? [
            'is_break' => (bool) $r->is_break, 'starts_at' => substr($r->starts_at, 0, 5), 'ends_at' => substr($r->ends_at, 0, 5),
        ] : []);
    }

    private function sqlTime(string $time): string
    {
        return substr($time, 0, 5).':00';
    }
}
