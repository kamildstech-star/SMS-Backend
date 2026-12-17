<?php

namespace App\Domain\Portal;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalIdentities
{
    public function __construct(private readonly AccessAdministration $writes) {}

    public function list(User $actor, array $input): array
    {
        $this->authorize($actor);
        $d = StudentData::validate($input, ['q' => ['nullable', 'string', 'max:100'], 'status' => ['in:active,revoked']]);
        $rows = $this->projection((int) $actor->school_id)
            ->when(($d['q'] ?? '') !== '', fn ($q) => $q->where(fn ($match) => $match
                ->whereLike('account.name', '%'.trim($d['q']).'%')
                ->orWhereLike('s.name', '%'.trim($d['q']).'%')->orWhereLike('g.name', '%'.trim($d['q']).'%')))
            ->when(($d['status'] ?? null) === 'active', fn ($q) => $q->whereNull('p.revoked_at'))
            ->when(($d['status'] ?? null) === 'revoked', fn ($q) => $q->whereNotNull('p.revoked_at'))
            ->orderByDesc('p.id')->limit(100)->get();

        return $rows->map($this->project(...))->all();
    }

    public function options(User $actor, array $input): array
    {
        $this->authorize($actor);
        $d = StudentData::validate($input, ['q' => ['nullable', 'string', 'max:100']]);
        $term = '%'.trim($d['q'] ?? '').'%';
        $school = (int) $actor->school_id;
        $accounts = DB::table('users as u')->join('role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', fn ($j) => $j->on('r.school_id', '=', 'u.school_id')->on('r.id', '=', 'ru.role_id'))
            ->where('u.school_id', $school)->where('u.is_active', true)->where('u.id', '!=', $actor->id)
            ->where('r.is_system', true)->whereIn('r.slug', ['parent', 'student'])->whereLike('u.name', $term)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('role_user as other_role')->join('roles as other', 'other.id', '=', 'other_role.role_id')
                ->whereColumn('other_role.user_id', 'u.id')->whereColumn('other.school_id', 'u.school_id')->whereColumn('other.id', '!=', 'r.id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('permission_role as pr')->join('permissions as perm', 'perm.id', '=', 'pr.permission_id')
                ->whereColumn('pr.role_id', 'r.id')->where('perm.name', PortalAccess::VIEW))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('permission_role as pr')->join('permissions as perm', 'perm.id', '=', 'pr.permission_id')
                ->whereColumn('pr.role_id', 'r.id')->where('perm.name', '!=', PortalAccess::VIEW))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('portal_identities as p')->whereColumn('p.user_id', 'u.id')
                ->whereColumn('p.school_id', 'u.school_id')->whereNull('p.revoked_at'))
            ->orderBy('u.name')->orderBy('u.id')->limit(100)->get(['u.id', 'u.name', 'r.slug as kind']);
        $students = StudentData::scoped('students', $school)->where('status', 'active')
            ->where(fn ($q) => $q->whereLike('name', $term)->orWhereLike('admission_no', $term))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('portal_identities as p')->whereColumn('p.student_id', 'students.id')
                ->whereColumn('p.school_id', 'students.school_id')->whereNull('p.revoked_at'))
            ->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'name', 'admission_no']);
        $guardians = StudentData::scoped('guardians', $school)->whereLike('name', $term)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('portal_identities as p')->whereColumn('p.guardian_id', 'guardians.id')
                ->whereColumn('p.school_id', 'guardians.school_id')->whereNull('p.revoked_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('student_guardians as sg')
                ->join('students as s', fn ($j) => $j->on('s.school_id', '=', 'sg.school_id')->on('s.id', '=', 'sg.student_id'))
                ->whereColumn('sg.school_id', 'guardians.school_id')->whereColumn('sg.guardian_id', 'guardians.id')
                ->where('sg.verification_status', 'verified')->whereNotNull('sg.verified_at')->where('s.status', 'active'))
            ->orderBy('name')->orderBy('id')->limit(100)->get(['id', 'name']);

        return ['accounts' => $accounts->all(), 'students' => $students->all(), 'guardians' => $guardians->all()];
    }

    public function verify(User $actor, array $input): array
    {
        $this->authorize($actor);
        $d = StudentData::validate($input, [
            'user_id' => StudentData::id(), 'student_id' => ['nullable', 'integer', 'min:1'],
            'guardian_id' => ['nullable', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $student = $d['student_id'] ?? null;
        $guardian = $d['guardian_id'] ?? null;
        StudentData::require(($student === null) !== ($guardian === null), 'student_id', 'Choose exactly one student or one guardian record.');
        $kind = $student !== null ? 'student' : 'parent';

        return $this->writes->write($actor, function (School $school, User $current) use ($d, $student, $guardian, $kind) {
            $this->authorize($current);
            abort_if((int) $current->id === $d['user_id'], 403, 'You cannot verify your own account link.');
            $target = $school->users()->whereKey($d['user_id'])->firstOrFail();
            StudentData::require(PortalAccess::familyRole($target) === $kind && $target->permissionNames() === [PortalAccess::VIEW],
                'user_id', 'Choose an active account with only the corresponding built-in Parent or Student role and portal permission.');
            if ($student !== null) {
                $pupil = StudentData::find('students', $school->id, $student);
                StudentData::require($pupil->status === 'active', 'student_id', 'Choose an active student.');
            } else {
                StudentData::find('guardians', $school->id, $guardian);
                StudentData::require(PortalAccess::guardianStudents($school->id, $guardian)->exists(),
                    'guardian_id', 'Verify at least one active guardian-to-student relationship first.');
            }
            $duplicate = StudentData::scoped('portal_identities', $school->id)->whereNull('revoked_at')->where(fn ($q) => $q->where('user_id', $d['user_id'])->orWhere($student !== null ? 'student_id' : 'guardian_id', $student ?? $guardian))->exists();
            abort_if($duplicate, 409, 'An active identity already uses this account or record. Revoke it before making a new link.');
            $id = StudentData::insert('portal_identities', $school->id, [
                'user_id' => $d['user_id'], 'student_id' => $student, 'guardian_id' => $guardian, 'kind' => $kind,
                'verified_by' => $current->id, 'verified_at' => now(), 'verified_reason' => trim($d['reason']),
                'email_fingerprint' => PortalAccess::emailFingerprint($target),
            ]);
            Audit::record($school->id, $current->id, 'portal.identity.verified', 'portal_identities', $id, ['kind' => $kind]);

            return $this->project($this->projection($school->id)->where('p.id', $id)->firstOrFail());
        });
    }

    public function revoke(User $actor, int $id, array $input): array
    {
        $this->authorize($actor);
        $d = StudentData::validate($input, ['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($d, $id) {
            $this->authorize($current);
            $row = StudentData::find('portal_identities', $school->id, $id);
            if ($row->revoked_at === null) {
                StudentData::update('portal_identities', $school->id, $id, [
                    'revoked_at' => now(), 'revoked_by' => $current->id, 'revoked_reason' => trim($d['reason']),
                ]);
                Audit::record($school->id, $current->id, 'portal.identity.revoked', 'portal_identities', $id, ['kind' => $row->kind]);
            }

            return $this->project($this->projection($school->id)->where('p.id', $id)->firstOrFail());
        });
    }

    /** Called inside the school-locked user update. Reverting an address cannot re-enable the old link. */
    public static function revokeForAddressChange(School $school, User $actor, User $target): void
    {
        $row = StudentData::scoped('portal_identities', $school->id)->where('user_id', $target->id)
            ->whereNull('revoked_at')->first(['id', 'kind']);
        if ($row !== null) {
            StudentData::update('portal_identities', $school->id, $row->id, [
                'revoked_at' => now(), 'revoked_by' => $actor->id, 'revoked_reason' => 'Account email changed.',
            ]);
            Audit::record($school->id, $actor->id, 'portal.identity.revoked', 'portal_identities', $row->id, [
                'kind' => $row->kind, 'reason_code' => 'account_email_changed',
            ]);
        }
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->allows(PortalAccess::MANAGE) && ! PortalAccess::hasFamilyRole($actor),
            403, 'You may not manage portal identities.');
    }

    private function projection(int $school): Builder
    {
        return DB::table('portal_identities as p')
            ->join('users as account', fn ($j) => $j->on('account.school_id', '=', 'p.school_id')->on('account.id', '=', 'p.user_id'))
            ->leftJoin('students as s', fn ($j) => $j->on('s.school_id', '=', 'p.school_id')->on('s.id', '=', 'p.student_id'))
            ->leftJoin('guardians as g', fn ($j) => $j->on('g.school_id', '=', 'p.school_id')->on('g.id', '=', 'p.guardian_id'))
            ->where('p.school_id', $school)
            ->select(['p.id', 'p.kind', 'p.user_id', 'p.student_id', 'p.guardian_id', 'p.verified_at', 'p.revoked_at', 'account.name as user_name'])
            ->selectRaw('COALESCE(s.name, g.name) as subject_name');
    }

    private function project(object $row): array
    {
        return StudentData::fields($row, ['id', 'kind', 'user_id', 'user_name', 'student_id', 'guardian_id', 'subject_name', 'verified_at', 'revoked_at'])
            + ['status' => $row->revoked_at === null ? 'active' : 'revoked'];
    }
}
