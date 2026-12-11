<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Students\Admissions;
use App\Domain\Students\GuardianRecords;
use App\Domain\Students\StudentAccess;
use App\Domain\Students\StudentRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StudentLifecycleController
{
    public function __construct(
        private readonly Admissions $admissions,
        private readonly StudentRecords $students,
        private readonly GuardianRecords $guardians,
    ) {}

    public function admissionsSummary(Request $request): JsonResponse
    {
        return $this->data($this->admissions->summary($request->user()));
    }

    public function enquiries(Request $request): JsonResponse
    {
        StudentAccess::require($request->user(), 'admissions.view');

        return response()->json($this->admissions->enquiries($request->user(), $this->filters($request, ['open', 'closed'])));
    }

    public function enquiry(Request $request, int $id): JsonResponse
    {
        return $this->data($this->admissions->enquiry($request->user(), $id));
    }

    public function createEnquiry(Request $request): JsonResponse
    {
        return $this->data($this->admissions->saveEnquiry($request->user(), null, $request->all()), 201);
    }

    public function updateEnquiry(Request $request, int $id): JsonResponse
    {
        return $this->data($this->admissions->saveEnquiry($request->user(), $id, $request->all()));
    }

    public function applications(Request $request): JsonResponse
    {
        StudentAccess::require($request->user(), 'admissions.view');

        return response()->json($this->admissions->index($request->user(), $this->filters($request, ['draft', 'submitted', 'in_review', 'approved', 'rejected'], true)));
    }

    public function application(Request $request, int $id): JsonResponse
    {
        return $this->data($this->admissions->show($request->user(), $id));
    }

    public function createApplication(Request $request): JsonResponse
    {
        return $this->data($this->admissions->save($request->user(), null, $request->all()), 201);
    }

    public function updateApplication(Request $request, int $id): JsonResponse
    {
        return $this->data($this->admissions->save($request->user(), $id, $request->all()));
    }

    public function applicationTransition(Request $request, int $id, string $action): JsonResponse
    {
        return $this->data($this->admissions->transition($request->user(), $id, $action, $request->all()));
    }

    public function students(Request $request): JsonResponse
    {
        StudentAccess::require($request->user(), 'students.view');

        return response()->json($this->students->index($request->user(), $this->filters($request, ['inactive', 'active', 'withdrawn', 'graduated'], true)));
    }

    public function options(Request $request): JsonResponse
    {
        return $this->data($this->students->options($request->user()));
    }

    public function student(Request $request, int $id): JsonResponse
    {
        return $this->data($this->students->show($request->user(), $id));
    }

    public function createStudent(Request $request): JsonResponse
    {
        return $this->data($this->students->save($request->user(), null, $request->all()), 201);
    }

    public function updateStudent(Request $request, int $id): JsonResponse
    {
        return $this->data($this->students->save($request->user(), $id, $request->all()));
    }

    public function enrollment(Request $request, int $id): JsonResponse
    {
        return $this->data($this->students->enroll($request->user(), $id, $request->all()), 201);
    }

    public function transfer(Request $request, int $id): JsonResponse
    {
        return $this->data($this->students->transfer($request->user(), $id, $request->all()));
    }

    public function exit(Request $request, int $id, string $action): JsonResponse
    {
        return $this->data($this->students->exit($request->user(), $id, $action, $request->all()));
    }

    public function guardians(Request $request): JsonResponse
    {
        StudentAccess::require($request->user(), 'guardians.view');

        return response()->json($this->guardians->index($request->user(), $this->filters($request)));
    }

    public function guardian(Request $request, int $id): JsonResponse
    {
        return $this->data($this->guardians->show($request->user(), $id));
    }

    public function createGuardian(Request $request): JsonResponse
    {
        return $this->data($this->guardians->save($request->user(), null, $request->all()), 201);
    }

    public function updateGuardian(Request $request, int $id): JsonResponse
    {
        return $this->data($this->guardians->save($request->user(), $id, $request->all()));
    }

    public function studentGuardians(Request $request, int $id): JsonResponse
    {
        return $this->data($this->guardians->links($request->user(), $id));
    }

    public function linkGuardian(Request $request, int $id): JsonResponse
    {
        return $this->data($this->guardians->link($request->user(), $id, null, $request->all()), 201);
    }

    public function updateGuardianLink(Request $request, int $id, int $linkId): JsonResponse
    {
        return $this->data($this->guardians->link($request->user(), $id, $linkId, $request->all()));
    }

    public function verifyGuardianLink(Request $request, int $id, int $linkId, string $action): JsonResponse
    {
        return $this->data($this->guardians->verify($request->user(), $id, $linkId, $action, $request->all()));
    }

    private function filters(Request $request, array $states = [], bool $hasYear = false): array
    {
        $rules = ['q' => ['nullable', 'string', 'max:100'], 'page' => ['integer', 'between:1,1000000'], 'per_page' => ['integer', 'between:1,100']];
        if ($states !== []) {
            $rules['status'] = ['required', 'in:'.implode(',', $states)];
        }
        if ($hasYear) {
            $rules['year_id'] = ['integer', 'min:1'];
        }
        $data = $request->validate(array_map(fn (array $rule) => ['sometimes', ...$rule], $rules));
        if (isset($data['year_id'])) {
            $data['year_id'] = (int) $data['year_id'];
        }

        return $data;
    }

    private function data(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
