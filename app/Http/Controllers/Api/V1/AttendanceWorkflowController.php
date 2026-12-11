<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attendance\AttendanceAccess;
use App\Domain\Attendance\AttendanceWorkflows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceWorkflowController
{
    public function __construct(private readonly AttendanceWorkflows $workflows) {}

    public function leaveRequests(Request $request): JsonResponse
    {
        AttendanceAccess::require($request->user());
        $filters = $request->validate(self::filters() + ['student_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($this->workflows->leaveRequests($request->user(), $filters));
    }

    public function requestLeave(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->workflows->requestLeave($request->user(), $request->all())], 201);
    }

    public function reviewLeave(Request $request, int $id, string $action): JsonResponse
    {
        return response()->json(['data' => $this->workflows->reviewLeave($request->user(), $id, $action, $request->all())]);
    }

    public function amendments(Request $request): JsonResponse
    {
        AttendanceAccess::require($request->user());
        $filters = $request->validate(self::filters());

        return response()->json($this->workflows->amendments($request->user(), $filters));
    }

    public function requestAmendment(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->workflows->requestAmendment($request->user(), $id, $request->all())], 201);
    }

    public function reviewAmendment(Request $request, int $id, string $action): JsonResponse
    {
        return response()->json(['data' => $this->workflows->reviewAmendment($request->user(), $id, $action, $request->all())]);
    }

    private static function filters(): array
    {
        return [
            'year_id' => ['sometimes', 'integer', 'min:1'],
            'section_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:requested,approved,rejected'],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }
}
