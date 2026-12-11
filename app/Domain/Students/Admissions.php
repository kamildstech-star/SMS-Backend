<?php

namespace App\Domain\Students;

use App\Domain\Access\AccessAdministration;
use App\Domain\StudentIntake\PrivateDocuments;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final class Admissions
{
    private const ENQUIRY_FIELDS = ['id', 'reference', 'student_name', 'contact_name', 'contact_phone', 'notes', 'status'];

    private const APPLICATION_FIELDS = ['id', 'reference', 'enquiry_id', 'name', 'date_of_birth', 'year_id', 'year_class_id', 'section_id',
        'year_name', 'year_status', 'class_name', 'section_name', 'starts_on', 'contact_name', 'contact_phone', 'notes', 'status',
        'version', 'student_id', 'reviewed_at', 'decided_at', 'decision_reason'];

    private const STATES = ['draft', 'submitted', 'in_review', 'approved', 'rejected'];

    public function __construct(
        private readonly AccessAdministration $access,
        private readonly StudentRecords $students,
        private readonly GuardianRecords $guardians,
        private readonly PrivateDocuments $documents,
    ) {}

    public function summary(User $actor): array
    {
        StudentAccess::require($actor, 'admissions.view');
        $scope = $actor->school_id;
        $counts = StudentData::scoped('admission_applications', $scope)->selectRaw('status, count(*) as count')
            ->groupBy('status')->pluck('count', 'status');
        $result = ['open_enquiries' => StudentData::scoped('admission_enquiries', $scope)->where('status', 'open')->count()];
        foreach (self::STATES as $status) {
            $result[$status] = (int) ($counts[$status] ?? 0);
        }

        return $result;
    }

    public function enquiries(User $actor, array $filter): array
    {
        StudentAccess::require($actor, 'admissions.view');
        $query = StudentData::scoped('admission_enquiries', $actor->school_id)->orderByDesc('id');
        StudentData::search($query, ['reference', 'student_name', 'contact_name'], $filter['q'] ?? null);
        if (isset($filter['status'])) {
            $query->where('status', $filter['status']);
        }

        return StudentData::page($query, $filter, fn (array $rows) => array_map(
            fn (object $row) => StudentData::fields($row, self::ENQUIRY_FIELDS), $rows));
    }

    public function enquiry(User $actor, int $id): array
    {
        StudentAccess::require($actor, 'admissions.view');

        return StudentData::fields(StudentData::find('admission_enquiries', $actor->school_id, $id), self::ENQUIRY_FIELDS);
    }

    public function saveEnquiry(User $actor, ?int $id, array $input): array
    {
        StudentAccess::require($actor, 'admissions.view', 'admissions.manage');
        $rules = [
            'student_name' => ['required', 'string', 'max:160'], 'contact_name' => ['required', 'string', 'max:160'],
            'contact_phone' => StudentData::phone(true), 'notes' => ['nullable', 'string', 'max:1000'],
        ];
        if ($id !== null) {
            $rules['status'] = ['required', 'in:open,closed'];
        }
        $data = StudentData::validate($input, $rules, $id !== null);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $data) {
            StudentAccess::require($current, 'admissions.view', 'admissions.manage');
            if ($id === null) {
                $id = StudentData::insert('admission_enquiries', $school->id, $data + [
                    'reference' => StudentData::reference($school, 'admission_enquiry', 'ENQ-'), 'status' => 'open',
                ]);
                Audit::record($school->id, $current->id, 'admissions.enquiry_created', 'admission_enquiries', $id);
            } else {
                $old = StudentData::find('admission_enquiries', $school->id, $id);
                $changes = array_filter($data, fn ($value, string $field) => $value !== $old->{$field}, ARRAY_FILTER_USE_BOTH);
                if ($changes !== []) {
                    StudentData::update('admission_enquiries', $school->id, $id, $changes);
                    Audit::record($school->id, $current->id, 'admissions.enquiry_updated', 'admission_enquiries', $id, ['fields' => array_keys($changes)]);
                }
            }

            return StudentData::fields(StudentData::find('admission_enquiries', $school->id, $id), self::ENQUIRY_FIELDS);
        });
    }

    public function index(User $actor, array $filter): array
    {
        StudentAccess::require($actor, 'admissions.view');
        $query = $this->projection($actor->school_id)->orderByDesc('admission_applications.id');
        StudentData::search($query, ['admission_applications.reference', 'admission_applications.name', 'admission_applications.contact_name'], $filter['q'] ?? null);
        if (isset($filter['status'])) {
            $query->where('admission_applications.status', $filter['status']);
        }
        if (isset($filter['year_id'])) {
            StudentData::find('academic_years', $actor->school_id, $filter['year_id']);
            $query->where('admission_applications.year_id', $filter['year_id']);
        }

        return StudentData::page($query, $filter,
            fn (array $rows) => array_map(fn (object $row) => StudentData::fields($row, self::APPLICATION_FIELDS), $rows));
    }

    public function show(User $actor, int $id): array
    {
        StudentAccess::require($actor, 'admissions.view');

        return $this->detail($actor, $id);
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        StudentAccess::require($actor, 'admissions.view', 'admissions.manage');
        $declared = $this->declarations($input, $actor);
        $rules = StudentData::placementRules() + [
            'name' => ['required', 'string', 'max:160'], 'date_of_birth' => StudentData::date(),
            'contact_name' => ['nullable', 'string', 'max:160'], 'contact_phone' => StudentData::phone(),
            'notes' => ['nullable', 'string', 'max:1000'], 'enquiry_id' => ['nullable', 'integer', 'min:1'],
        ];
        if ($id !== null) {
            $rules['expected_version'] = ['integer', 'min:1'];
        }
        $data = StudentData::validate($input, $rules, $id !== null);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $data, $declared) {
            StudentAccess::require($current, 'admissions.view', 'admissions.manage');
            $old = $id === null ? null : StudentData::find('admission_applications', $school->id, $id);
            if ($old !== null) {
                abort_unless($old->status === 'draft', 409, 'Only draft applications can be edited.');
                $this->version($old, $data);
                $originYear = StudentData::find('academic_years', $school->id, $old->year_id);
                abort_if($originYear->status === 'closed', 409, 'The application belongs to a closed academic year.');
            }
            unset($data['expected_version']);
            $merged = array_replace((array) $old, $data);
            $this->validateTarget($school, $merged);
            if (isset($merged['enquiry_id'])) {
                $enquiry = StudentData::scoped('admission_enquiries', $school->id)->where('id', $merged['enquiry_id'])->exists();
                StudentData::require($enquiry, 'enquiry_id', 'Select an enquiry from this school.');
            }

            if ($id === null) {
                $id = StudentData::insert('admission_applications', $school->id, $data + [
                    'reference' => StudentData::reference($school, 'admission_application', 'APP-'), 'status' => 'draft', 'version' => 1,
                ]);
                Audit::record($school->id, $current->id, 'admissions.draft_created', 'admission_applications', $id);
            } else {
                StudentData::update('admission_applications', $school->id, $id, $data + ['version' => (int) $old->version + 1]);
                Audit::record($school->id, $current->id, 'admissions.draft_updated', 'admission_applications', $id, ['fields' => array_keys($data)]);
            }
            if ($declared !== null) {
                StudentAccess::require($current, 'guardians.view', 'guardians.links.manage');
                StudentData::scoped('admission_application_guardians', $school->id)->where('application_id', $id)->delete();
                foreach ($declared as $entry) {
                    $belongs = StudentData::scoped('guardians', $school->id)->where('id', $entry['guardian_id'])->exists();
                    StudentData::require($belongs, 'guardians', 'All declared guardians must belong to this school.');
                    StudentData::insert('admission_application_guardians', $school->id, $entry + ['application_id' => $id]);
                }
            }

            return $this->detail($current, $id);
        });
    }

    public function transition(User $actor, int $id, string $action, array $input): array
    {
        [$capability, $requiredState, $nextState] = match ($action) {
            'submit' => ['admissions.manage', 'draft', 'submitted'],
            'review' => ['admissions.review', 'submitted', 'in_review'],
            'approve' => ['admissions.approve', 'in_review', 'approved'],
            'reject' => ['admissions.reject', 'in_review', 'rejected'],
            default => abort(404),
        };
        StudentAccess::require($actor, 'admissions.view', $capability);
        $rules = ['expected_version' => ['integer', 'min:1']];
        if ($action === 'reject') {
            $rules['reason'] = ['required', 'string', 'max:1000'];
        }
        $data = StudentData::validate($input, $rules);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $action, $capability, $requiredState, $nextState, $data) {
            StudentAccess::require($current, 'admissions.view', $capability);
            $row = StudentData::find('admission_applications', $school->id, $id);
            if ($row->status === $nextState) {
                if ($action === 'reject') {
                    abort_unless($row->decision_reason === $data['reason'], 409, 'A different rejection is already recorded.');
                }

                return $this->detail($current, $id);
            }
            abort_unless($row->status === $requiredState, 409, 'The application is not in the required state. Refresh before continuing.');
            $this->version($row, $data);
            $year = StudentData::find('academic_years', $school->id, $row->year_id);
            abort_if($year->status === 'closed', 409, 'The application belongs to a closed academic year.');
            $updates = ['status' => $nextState, 'version' => (int) $row->version + 1];
            $summary = ['previous_status' => $row->status, 'status' => $nextState];
            if ($action === 'submit' || $action === 'approve') {
                $this->validateTarget($school, (array) $row);
                [$required, $missing] = $this->documentChecklist($row);
                StudentData::require($missing === [], 'documents',
                    'Upload all required admission documents before continuing: '.implode(', ', array_map(
                        static fn (string $kind): string => str_replace('_', ' ', $kind), $missing)).'.');
                // Keep a stable checklist from submission onward, even after config changes.
                // Pre-upgrade pending applications adopt the configured policy at approval.
                $updates['required_document_kinds'] = json_encode($required, JSON_THROW_ON_ERROR);
                if ($action === 'submit') {
                    $this->validateNewSubmission($school, $row);
                }
            }
            if ($action === 'review') {
                $updates += ['reviewed_by' => $current->id, 'reviewed_at' => now()];
            }
            if (in_array($action, ['approve', 'reject'], true)) {
                $updates += ['decided_by' => $current->id, 'decided_at' => now(), 'decision_reason' => $data['reason'] ?? null];
                if ($action === 'approve') {
                    $declared = StudentData::scoped('admission_application_guardians', $school->id)->where('application_id', $id)
                        ->get(['guardian_id', 'relationship']);
                    if ($declared->isNotEmpty()) {
                        StudentAccess::require($current, 'guardians.view', 'guardians.links.manage');
                    }
                    // Conversion, number allocation, first placement and claimed links commit or roll back together.
                    $student = $this->students->createWithinLock($school, $current, ['name' => $row->name, 'date_of_birth' => $row->date_of_birth], $id);
                    $enrollment = $this->students->enrollWithinLock($school, $current, $student, array_intersect_key((array) $row, StudentData::placementRules()));
                    foreach ($declared as $entry) {
                        $this->guardians->declaredWithinLock($school, $current, $student, (array) $entry);
                    }
                    $summary += ['student_id' => $student, 'enrollment_id' => $enrollment];
                }
            }
            StudentData::update('admission_applications', $school->id, $id, $updates);
            Audit::record($school->id, $current->id, 'admissions.'.$nextState, 'admission_applications', $id, $summary);

            return $this->detail($current, $id);
        });
    }

    private function validateNewSubmission(School $school, object $row): void
    {
        StudentData::identity($school, (array) $row);
        $normalized = mb_strtolower(Str::squish($row->name));
        $alreadyPending = StudentData::scoped('admission_applications', $school->id)
            ->where('year_id', $row->year_id)->where('date_of_birth', $row->date_of_birth)
            ->whereIn('status', ['submitted', 'in_review'])->where('id', '!=', $row->id)
            ->pluck('name')->contains(static fn (string $name): bool => mb_strtolower(Str::squish($name)) === $normalized);
        StudentData::require(! $alreadyPending, 'name',
            'An application with this exact name and birth date is already pending in this academic year. Review that application before submitting another.');
    }

    private function documentChecklist(object $row, bool $inspect = true): array
    {
        $final = in_array($row->status, ['approved', 'rejected'], true);
        if ($row->required_document_kinds !== null) {
            $required = json_decode($row->required_document_kinds, true, flags: JSON_THROW_ON_ERROR);
        } elseif ($final) {
            $required = [];
        } else {
            $configured = config('sms.admission_required_documents');
            $required = is_string($configured) ? array_values(array_unique(array_filter(
                array_map('trim', explode(',', $configured)), static fn (string $kind): bool => $kind !== ''
            ))) : null;
            abort_if($required === null || array_diff($required, PrivateDocuments::KINDS) !== [],
                503, 'The admission document requirements are not configured correctly. Ask the school administrator.');
        }

        $missing = $final || ! $inspect ? null : array_values(array_diff(
            $required, $this->documents->availableKinds((int) $row->school_id, (int) $row->id, $required),
        ));

        return [$required, $missing];
    }

    private function version(object $old, array $data): void
    {
        if (isset($data['expected_version'])) {
            abort_unless($data['expected_version'] === (int) $old->version, 409, 'This application changed. Reload it before applying another update.');
        }
    }

    private function validateTarget(School $school, array $data): void
    {
        StudentData::require($data['date_of_birth'] < StudentData::today($school), 'date_of_birth', 'Date of birth must be before today.');
        StudentData::require($data['date_of_birth'] < $data['starts_on'], 'starts_on', 'Enrollment must be after the birth date.');
        StudentData::target($school, $data, checkCapacity: false);
    }

    private function declarations(array &$input, User $actor): ?array
    {
        if (! array_key_exists('guardians', $input)) {
            return null;
        }
        StudentAccess::require($actor, 'guardians.view', 'guardians.links.manage');
        $declarations = $input['guardians'];
        unset($input['guardians']);
        StudentData::require(is_array($declarations) && array_is_list($declarations) && count($declarations) <= 10,
            'guardians', 'Provide up to ten declared guardians.');
        $result = [];
        foreach ($declarations as $entry) {
            StudentData::require(is_array($entry), 'guardians', 'Provide a guardian and relationship for each entry.');
            $entry = StudentData::validate($entry, ['guardian_id' => StudentData::id(), 'relationship' => ['required', 'string', 'max:48']]);
            StudentData::require(! isset($result[$entry['guardian_id']]), 'guardians', 'A guardian can be declared only once per application.');
            $result[$entry['guardian_id']] = $entry;
        }

        return array_values($result);
    }

    private function projection(int $scope): Builder
    {
        return StudentData::scoped('admission_applications', $scope)
            ->join('academic_years', 'academic_years.id', '=', 'admission_applications.year_id')
            ->join('year_classes', 'year_classes.id', '=', 'admission_applications.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->join('sections', 'sections.id', '=', 'admission_applications.section_id')
            ->leftJoin('students', function ($join) {
                $join->on('students.school_id', '=', 'admission_applications.school_id')
                    ->on('students.admission_application_id', '=', 'admission_applications.id');
            })
            ->select('admission_applications.*', 'academic_years.name as year_name', 'academic_years.status as year_status',
                'classes.name as class_name', 'sections.name as section_name', 'students.id as student_id');
    }

    private function detail(User $actor, int $id): array
    {
        $row = $this->projection($actor->school_id)->where('admission_applications.id', $id)->first();
        abort_if($row === null, 404, 'Application not found in this school.');
        $guardians = [];
        if ($actor->allows('guardians.view')) {
            $guardians = StudentData::scoped('admission_application_guardians', $actor->school_id)
                ->where('admission_application_guardians.application_id', $id)->join('guardians', 'guardians.id', '=', 'admission_application_guardians.guardian_id')
                ->orderBy('admission_application_guardians.id')->get(['guardian_id', 'relationship', 'guardians.name as guardian_name'])
                ->map(fn (object $guardian) => StudentData::fields($guardian, ['guardian_id', 'guardian_name', 'relationship']))->all();
        }

        $canInspectChecklist = $actor->allows('documents.view') || $actor->allows('admissions.manage')
            || $actor->allows('admissions.review') || $actor->allows('admissions.approve');
        [$required, $missing] = $this->documentChecklist($row, $canInspectChecklist);

        return StudentData::fields($row, self::APPLICATION_FIELDS) + [
            'guardians' => $guardians,
            'required_document_kinds' => $required,
            'missing_document_kinds' => $missing,
        ];
    }
}
