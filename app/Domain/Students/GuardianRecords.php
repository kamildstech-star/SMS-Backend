<?php

namespace App\Domain\Students;

use App\Domain\Access\AccessAdministration;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;

final class GuardianRecords
{
    private const FIELDS = ['id', 'name', 'phone', 'email', 'address', 'notes'];

    private const LINK_FIELDS = ['id', 'student_id', 'guardian_id', 'guardian_name', 'student_name', 'admission_no',
        'relationship', 'is_primary', 'can_pick_up', 'notes', 'verification_status', 'verified_at'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function index(User $actor, array $filter): array
    {
        StudentAccess::require($actor, 'guardians.view');
        $query = StudentData::scoped('guardians', $actor->school_id)->orderBy('name')->orderBy('id');
        StudentData::search($query, ['name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter,
            fn (array $rows) => array_map(fn (object $row) => StudentData::fields($row, self::FIELDS), $rows));
    }

    public function show(User $actor, int $id): array
    {
        StudentAccess::require($actor, 'guardians.view');

        return $this->detail($actor, $id);
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        StudentAccess::require($actor, 'guardians.view', 'guardians.manage');
        $data = StudentData::validate($input, [
            'name' => ['required', 'string', 'max:160'], 'phone' => StudentData::phone(),
            'email' => ['nullable', 'email:rfc', 'max:254'], 'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], $id !== null);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $data) {
            StudentAccess::require($current, 'guardians.view', 'guardians.manage');
            if ($id === null) {
                $id = StudentData::insert('guardians', $school->id, $data);
                Audit::record($school->id, $current->id, 'guardians.created', 'guardians', $id);
            } else {
                $row = StudentData::find('guardians', $school->id, $id);
                $changes = array_filter($data, fn ($value, string $field) => $value !== $row->{$field}, ARRAY_FILTER_USE_BOTH);
                if (isset($changes['name'])) {
                    $verified = StudentData::scoped('student_guardians', $school->id)->where('guardian_id', $id)
                        ->where('verification_status', 'verified')->exists();
                    abort_if($verified, 409, 'Revoke the affected verified links before changing this guardian identity name.');
                }
                if ($changes !== []) {
                    StudentData::update('guardians', $school->id, $id, $changes);
                    Audit::record($school->id, $current->id, 'guardians.updated', 'guardians', $id, ['fields' => array_keys($changes)]);
                }
            }

            return $this->detail($current, $id);
        });
    }

    public function links(User $actor, int $student): array
    {
        StudentAccess::require($actor, 'students.view', 'guardians.view');
        StudentData::find('students', $actor->school_id, $student);

        return self::studentLinks($actor->school_id, $student);
    }

    public static function studentLinks(int $school, int $student): array
    {
        return StudentData::scoped('student_guardians', $school)->where('student_guardians.student_id', $student)
            ->join('guardians', 'guardians.id', '=', 'student_guardians.guardian_id')
            ->orderByDesc('student_guardians.is_primary')->orderBy('student_guardians.id')
            ->get(['student_guardians.*', 'guardians.name as guardian_name'])
            ->map(self::projectLink(...))->all();
    }

    public function link(User $actor, int $student, ?int $id, array $input): array
    {
        StudentAccess::require($actor, 'students.view', 'guardians.view', 'guardians.links.manage');
        $rules = [
            'relationship' => ['required', 'string', 'max:48'], 'is_primary' => ['boolean'],
            'can_pick_up' => ['boolean'], 'notes' => ['nullable', 'string', 'max:1000'],
        ];
        if ($id === null) {
            $rules['guardian_id'] = StudentData::id();
        }
        $data = StudentData::validate($input, $rules, $id !== null);

        return $this->access->write($actor, function (School $school, User $current) use ($student, $id, $data) {
            StudentAccess::require($current, 'students.view', 'guardians.view', 'guardians.links.manage');
            StudentData::find('students', $school->id, $student);
            if (! empty($data['is_primary'])) {
                $primary = StudentData::scoped('student_guardians', $school->id)->where('student_id', $student)->where('is_primary', true)
                    ->when($id !== null, fn (Builder $q) => $q->whereNot('id', $id))->exists();
                StudentData::require(! $primary, 'is_primary', 'Unmark the existing primary contact first.');
            }
            if ($id === null) {
                $id = $this->declaredWithinLock($school, $current, $student, $data);
            } else {
                $old = $this->providedLink($school->id, $student, $id);
                if ($old->verification_status === 'verified' && isset($data['relationship']) && $data['relationship'] !== $old->relationship) {
                    abort(409, 'Revoke verification before changing the relationship.');
                }
                if ($old->verification_status === 'revoked' && ! empty($data['is_primary'])) {
                    abort(409, 'Verify this revoked link again before assigning contact markers.');
                }
                $context = ['fields' => array_keys($data)];
                if (array_key_exists('can_pick_up', $data)) {
                    $verified = $old->verification_status === 'verified';
                    StudentData::require(! $data['can_pick_up'] || $verified, 'can_pick_up', 'Verify this relationship before allowing pickup.');
                    if ($verified && (bool) $old->can_pick_up !== $data['can_pick_up']) {
                        StudentAccess::require($current, 'guardians.links.verify');
                        $context['pickup_allowed'] = $data['can_pick_up'];
                    }
                }
                StudentData::update('student_guardians', $school->id, $id, $data);
                Audit::record($school->id, $current->id, 'guardians.link_updated', 'student_guardians', $id, $context);
            }

            return $this->linkProjection($school->id, $student, $id);
        });
    }

    /** Used by admission approval after validating same-school declared guardian references. */
    public function declaredWithinLock(School $school, User $current, int $student, array $data): int
    {
        StudentAccess::require($current, 'guardians.view', 'guardians.links.manage');
        $guardian = StudentData::scoped('guardians', $school->id)->where('id', $data['guardian_id'])->exists();
        StudentData::require($guardian, 'guardian_id', 'Select a guardian from this school.');
        $exists = StudentData::scoped('student_guardians', $school->id)->where('student_id', $student)->where('guardian_id', $data['guardian_id'])->exists();
        abort_if($exists, 409, 'This guardian is already linked to the student.');
        StudentData::require(empty($data['can_pick_up']), 'can_pick_up', 'Verify this relationship before allowing pickup.');
        $id = StudentData::insert('student_guardians', $school->id, $data + ['student_id' => $student, 'verification_status' => 'unverified']);
        Audit::record($school->id, $current->id, 'guardians.linked', 'student_guardians', $id, ['student_id' => $student]);

        return $id;
    }

    public function verify(User $actor, int $student, int $id, string $action, array $input): array
    {
        abort_unless(in_array($action, ['verify', 'revoke'], true), 404);
        StudentAccess::require($actor, 'students.view', 'guardians.view', 'guardians.links.verify');
        $rules = ['reason' => ['required', 'string', 'max:1000']];
        if ($action === 'verify') {
            $rules['method'] = ['required', 'string', 'in:school_record,in_person,other'];
        }
        $data = StudentData::validate($input, $rules);

        return $this->access->write($actor, function (School $school, User $current) use ($student, $id, $action, $data) {
            StudentAccess::require($current, 'students.view', 'guardians.view', 'guardians.links.verify');
            $link = $this->providedLink($school->id, $student, $id);
            $status = $action === 'verify' ? 'verified' : 'revoked';
            $prior = StudentData::scoped('guardian_verifications', $school->id)->where('student_guardian_id', $link->id)->orderByDesc('decision_version')->first();
            if ($prior?->decision === $status && $prior->method === ($data['method'] ?? null) && $prior->reason === $data['reason']) {
                return $this->linkProjection($school->id, $student, $id);
            }

            StudentData::insert('guardian_verifications', $school->id, [
                'student_guardian_id' => $id, 'actor_id' => $current->id, 'decision_version' => (int) ($prior->decision_version ?? 0) + 1,
                'decision' => $status, 'reason' => $data['reason'], 'method' => $data['method'] ?? null,
            ]);
            $changes = ['verification_status' => $status, 'verified_at' => $action === 'verify' ? now() : null];
            if ($action === 'revoke') {
                $changes += ['is_primary' => false, 'can_pick_up' => false];
            } elseif ($link->verification_status !== 'verified') {
                // Older installs may have stored this marker before the relationship was verified.
                $changes['can_pick_up'] = false;
            }
            StudentData::update('student_guardians', $school->id, $id, $changes);
            Audit::record($school->id, $current->id, 'guardians.link_'.$status, 'student_guardians', $id, ['student_id' => $student]);

            return $this->linkProjection($school->id, $student, $id);
        });
    }

    private function detail(User $user, int $id): array
    {
        $scope = $user->school_id;
        $row = StudentData::fields(StudentData::find('guardians', $scope, $id), self::FIELDS);
        if (! $user->allows('students.view')) {
            return $row + ['students' => []];
        }
        $links = StudentData::scoped('student_guardians', $scope)->where('student_guardians.guardian_id', $id)
            ->join('students', 'students.id', '=', 'student_guardians.student_id')->orderBy('students.name')->orderBy('student_guardians.id')
            ->get(['student_guardians.*', 'students.name as student_name', 'students.admission_no']);

        return $row + ['students' => $links->map(self::projectLink(...))->all()];
    }

    private function providedLink(int $school, int $student, int $id): object
    {
        $row = StudentData::scoped('student_guardians', $school)->where('student_id', $student)->where('id', $id)->first();
        abort_if($row === null, 404, 'Link not found on this student.');

        return $row;
    }

    private function linkProjection(int $school, int $student, int $id): array
    {
        $row = StudentData::scoped('student_guardians', $school)->where('student_guardians.student_id', $student)->where('student_guardians.id', $id)
            ->join('guardians', 'guardians.id', '=', 'student_guardians.guardian_id')
            ->first(['student_guardians.*', 'guardians.name as guardian_name']);
        abort_if($row === null, 404);

        return self::projectLink($row);
    }

    private static function projectLink(object $row): array
    {
        $link = StudentData::fields($row, self::LINK_FIELDS);
        $link['can_pick_up'] = $link['verification_status'] === 'verified' && $link['can_pick_up'];

        return $link;
    }
}
