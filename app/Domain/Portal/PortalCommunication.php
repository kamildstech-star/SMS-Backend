<?php

namespace App\Domain\Portal;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Domain\Teaching\TeachingAccess;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final class PortalCommunication
{
    public function __construct(private readonly AccessAdministration $writes) {}

    public function care(User $actor, int $student): array
    {
        PortalAccess::student($actor, $student);

        return StudentData::scoped('portal_care_requests', $actor->school_id)->where('student_id', $student)
            ->where('requested_by', $actor->id)->latest('id')->limit(100)->get()->map($this->careFields(...))->all();
    }

    public function requestCare(User $actor, int $student, array $input): array
    {
        PortalAccess::student($actor, $student);
        $d = StudentData::validate($input, ['kind' => ['required', 'in:leave,message,meeting'], 'subject' => ['required', 'string', 'max:140'],
            'message' => ['required', 'string', 'max:1500'], 'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d']]);
        $d['subject'] = trim($d['subject']);
        $d['message'] = trim($d['message']);
        StudentData::require($d['subject'] !== '', 'subject', 'Enter a subject.');
        StudentData::require($d['message'] !== '', 'message', 'Enter a message.');

        return $this->writes->write($actor, function (School $school, User $current) use ($student, $d) {
            PortalAccess::student($current, $student);
            $today = StudentData::today($school);
            $starts = $d['starts_on'] ?? null;
            $ends = $d['ends_on'] ?? null;
            if ($d['kind'] === 'message') {
                StudentData::require($starts === null && $ends === null, 'starts_on', 'Messages do not use dates.');
            } else {
                StudentData::require($starts !== null && $starts >= $today && $starts <= CarbonImmutable::parse($today)->addYear()->toDateString(),
                    'starts_on', 'Choose a current or future request date within one year.');
                if ($d['kind'] === 'leave') {
                    StudentData::require($ends !== null && $ends >= $starts
                        && $ends <= CarbonImmutable::parse($starts)->addDays(30)->toDateString(),
                        'ends_on', 'Choose an inclusive leave range of at most 31 days.');
                } else {
                    abort_unless(PortalAccess::kind($current) === 'parent', 403, 'Only a verified guardian can request a parent-teacher meeting.');
                    StudentData::require($ends === null, 'ends_on', 'A meeting request uses one proposed day.');
                }
            }
            $year = TeachingAccess::current($school->id);
            abort_unless($year !== null && TeachingAccess::roster($school->id, $year, $today)->where('p.student_id', $student)
                ->where('stu.status', 'active')->where('en.status', 'active')->exists(), 409, 'This pupil does not have a current placement.');
            // Bound the staff queue for each family account without affecting other children and staff.
            $mine = StudentData::scoped('portal_care_requests', $school->id)->where('student_id', $student)->where('requested_by', $current->id);
            abort_if((clone $mine)->where('status', 'pending')->count() >= 20, 429, 'There are too many open requests for this pupil.');
            $dupe = (clone $mine)->where('status', 'pending')->where('kind', $d['kind'])->where('subject', $d['subject'])->where('message', $d['message'])
                ->where('starts_on', $starts)->where('ends_on', $ends)->latest('id')->first();
            if ($dupe !== null) {
                return $this->careFields($dupe);
            }
            $id = StudentData::insert('portal_care_requests', $school->id, $d + ['student_id' => $student, 'requested_by' => $current->id]);
            Audit::record($school->id, $current->id, 'portal.care.requested', 'portal_care_requests', $id, ['kind' => $d['kind']]);

            return $this->careFields(StudentData::find('portal_care_requests', $school->id, $id));
        });
    }

    public function officeCare(User $actor, array $input): array
    {
        $this->office($actor);
        $d = StudentData::validate($input, ['kind' => ['in:leave,message,meeting'], 'status' => ['in:pending,responded,approved,declined']]);

        return StudentData::scoped('portal_care_requests', $actor->school_id)->when(isset($d['kind']), fn ($q) => $q->where('kind', $d['kind']))
            ->when(isset($d['status']), fn ($q) => $q->where('status', $d['status']))->latest('id')->limit(100)->get()->map($this->careFields(...))->all();
    }

    public function reviewCare(User $actor, int $id, array $input): array
    {
        $this->office($actor);
        $d = StudentData::validate($input, ['expected_version' => StudentData::id(), 'status' => ['required', 'in:responded,approved,declined'],
            'staff_response' => ['required', 'string', 'max:1500']]);
        $response = trim($d['staff_response']);
        StudentData::require($response !== '', 'staff_response', 'Give a response to the family.');

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d, $response) {
            $this->office($current);
            $row = StudentData::find('portal_care_requests', $school->id, $id);
            abort_unless($row->status === 'pending' && (int) $row->version === $d['expected_version'], 409, 'This request has already changed.');
            $outcomes = $row->kind === 'message' ? ['responded', 'declined'] : ['approved', 'declined'];
            StudentData::require(in_array($d['status'], $outcomes, true), 'status', 'Choose an outcome supported by this request.');
            StudentData::update('portal_care_requests', $school->id, $id, [
                'status' => $d['status'], 'staff_response' => $response, 'version' => $row->version + 1,
            ]);
            Audit::record($school->id, $current->id, 'portal.care.responded', 'portal_care_requests', $id, ['status' => $d['status']]);

            return $this->careFields(StudentData::find('portal_care_requests', $school->id, $id));
        });
    }

    /** Shared exact scope also used by the in-app notification inbox. */
    public function announcements(User $actor): array
    {
        $this->assertActive($actor);
        $school = (int) $actor->school_id;
        $scope = StudentData::scoped('portal_announcements', $school);
        $today = StudentData::today($actor->school);
        $year = TeachingAccess::current($school);
        $sections = [];
        if (PortalAccess::hasFamilyRole($actor)) {
            $children = PortalAccess::children($actor);
            // Verified link with no currently viewable pupil grants no announcement inbox.
            abort_if($children === [], 403, 'A current verified pupil link is required.');
            if ($year !== null) {
                $sections = TeachingAccess::roster($school, $year, $today)->whereIn('p.student_id', array_column($children, 'id'))
                    ->where('stu.status', 'active')->where('en.status', 'active')->distinct()->pluck('p.section_id')->all();
            }
            $scope->whereIn('audience', ['family', 'all']);
        } else {
            if ($actor->allows(PortalPermissions::COMMUNICATE)) {
                return $this->officeAnnouncements($actor);
            }
            abort_unless($actor->allows(PortalPermissions::ANNOUNCEMENTS), 403, 'Staff notice access is not granted.');
            $staff = StudentData::scoped('staff', $school)->where('user_id', $actor->id)->where('is_active', true)->first(['id']);
            abort_if($staff === null, 403, 'An active staff account is required.');
            if ($year !== null) {
                $sections = TeachingAccess::on(TeachingAccess::assignments($school)->where('ta.year_id', $year)
                    ->where('ta.staff_id', $staff->id), $today)->distinct()->pluck('ta.section_id')->all();
            }
            $scope->whereIn('audience', ['staff', 'all']);
        }
        $scope->where(fn (Builder $q) => $q->whereNull('section_id')->orWhereIn('section_id', $sections));

        return $this->noticeRows($scope);
    }

    public function announcementOptions(User $actor): array
    {
        $this->office($actor);
        $year = TeachingAccess::current($actor->school_id);

        return $year === null ? [] : TeachingAccess::sections($actor->school_id)->where('s.year_id', $year)
            ->orderBy('c.name')->orderBy('s.name')->limit(300)->get(['s.id', 's.name', 'c.name as class_name'])
            ->map(fn ($row) => StudentData::fields($row, ['id', 'name', 'class_name']))->all();
    }

    public function officeAnnouncements(User $actor): array
    {
        $this->office($actor);

        return $this->noticeRows(StudentData::scoped('portal_announcements', $actor->school_id));
    }

    public function publish(User $actor, array $input): array
    {
        $this->office($actor);
        $d = StudentData::validate($input, ['title' => ['required', 'string', 'max:140'], 'body' => ['required', 'string', 'max:4000'],
            'audience' => ['required', 'in:family,staff,all'], 'section_id' => ['nullable', 'integer', 'min:1']]);
        $d['title'] = trim($d['title']);
        $d['body'] = trim($d['body']);
        StudentData::require($d['title'] !== '', 'title', 'Enter a title.');
        StudentData::require($d['body'] !== '', 'body', 'Enter notice text.');

        return $this->writes->write($actor, function (School $school, User $current) use ($d) {
            $this->office($current);
            if (isset($d['section_id'])) {
                $year = TeachingAccess::current($school->id);
                StudentData::require($year !== null && TeachingAccess::sections($school->id)->where('s.year_id', $year)
                    ->where('s.id', $d['section_id'])->exists(), 'section_id', 'Choose a section from the current academic year.');
            }
            $id = StudentData::insert('portal_announcements', $school->id, $d + ['created_by' => $current->id, 'published_at' => now()]);
            PortalNotifications::event($school->id, 'announcement.published', $id);
            Audit::record($school->id, $current->id, 'portal.announcement.published', 'portal_announcements', $id, ['audience' => $d['audience']]);

            return $this->noticeFields(StudentData::find('portal_announcements', $school->id, $id));
        });
    }

    private function assertActive(User $actor): void
    {
        abort_unless($actor->is_active, 403, 'An active account is required.');
    }

    private function office(User $actor): void
    {
        $this->assertActive($actor);
        abort_unless(! PortalAccess::hasFamilyRole($actor) && $actor->allows(PortalPermissions::COMMUNICATE), 403, 'School communication office access is not granted.');
    }

    private function noticeRows(Builder $scope): array
    {
        return $scope->latest('id')->limit(100)->get()->map($this->noticeFields(...))->all();
    }

    private function noticeFields(object $row): array
    {
        return StudentData::fields($row, ['id', 'title', 'body', 'audience', 'section_id', 'published_at']);
    }

    private function careFields(object $row): array
    {
        return StudentData::fields($row, ['id', 'student_id', 'kind', 'subject', 'message', 'starts_on', 'ends_on', 'status', 'staff_response', 'version', 'created_at', 'updated_at']);
    }
}
