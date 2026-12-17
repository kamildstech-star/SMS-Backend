<?php

namespace App\Domain\Portal;

use App\Domain\Students\StudentData;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalAccess
{
    public const VIEW = 'portal.view';

    public const MANAGE = 'portal.identity.manage';

    public static function kind(User $actor): string
    {
        $kind = self::familyRole($actor);
        abort_unless($kind !== null && $actor->permissionNames() === [self::VIEW], 403, 'Use an authorized parent or student account.');

        return $kind;
    }

    public static function familyRole(User $actor): ?string
    {
        $roles = $actor->loadMissing('roles')->roles;
        $only = $roles->count() === 1 ? $roles->first() : null;

        return $actor->is_active && $only?->is_system && in_array($only->slug, ['parent', 'student'], true) ? $only->slug : null;
    }

    public static function hasFamilyRole(User $actor): bool
    {
        return $actor->loadMissing('roles')->roles->contains(fn ($role) => $role->is_system && in_array($role->slug, ['parent', 'student'], true));
    }

    public static function emailFingerprint(User $actor): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($actor->email)), (string) config('app.key'));
    }

    public static function guardianStudents(int $school, int $guardian): Builder
    {
        return DB::table('student_guardians as sg')
            ->join('students as s', fn ($join) => $join->on('s.school_id', '=', 'sg.school_id')->on('s.id', '=', 'sg.student_id'))
            ->where('sg.school_id', $school)->where('sg.guardian_id', $guardian)
            ->where('sg.verification_status', 'verified')->whereNotNull('sg.verified_at')
            ->where('s.status', 'active');
    }

    /** @return list<array{id:int,name:string,admission_no:string}> */
    public static function children(User $actor): array
    {
        $kind = self::kind($actor);
        $link = self::binding($actor, $kind);
        if ($link === null) {
            return [];
        }

        return self::scope($actor, $link)->select(['s.id', 's.name', 's.admission_no', 's.status'])
            ->orderBy('s.name')->orderBy('s.id')->get()->map(self::summary(...))->all();
    }

    public static function student(User $actor, int $studentId, bool $selfOnly = false): object
    {
        $kind = self::kind($actor);
        abort_if($selfOnly && $kind !== 'student', 403, 'Only the linked student can perform this action.');
        $link = self::binding($actor, $kind);
        abort_if($link === null, 404, 'Student unavailable.');
        $student = self::scope($actor, $link)->where('s.id', $studentId)->first(['s.id', 's.name', 's.admission_no', 's.status']);
        abort_if($student === null, 404, 'Student unavailable.');

        return $student;
    }

    public static function summary(object $student): array
    {
        return ['id' => (int) $student->id, 'name' => $student->name, 'admission_no' => $student->admission_no];
    }

    private static function binding(User $actor, string $kind): ?object
    {
        return StudentData::scoped('portal_identities', (int) $actor->school_id)
            ->where('user_id', $actor->id)->whereNull('revoked_at')->where('kind', $kind)
            ->where('email_fingerprint', self::emailFingerprint($actor))
            ->whereNotNull($kind === 'student' ? 'student_id' : 'guardian_id')
            ->whereNull($kind === 'student' ? 'guardian_id' : 'student_id')->first(['student_id', 'guardian_id']);
    }

    private static function scope(User $actor, object $link): Builder
    {
        if ($link->student_id !== null) {
            return DB::table('students as s')->where('s.school_id', $actor->school_id)
                ->where('s.id', $link->student_id)->where('s.status', 'active');
        }

        return self::guardianStudents((int) $actor->school_id, (int) $link->guardian_id);
    }
}
