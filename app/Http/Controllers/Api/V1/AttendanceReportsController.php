<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attendance\AttendanceAccess;
use App\Domain\Attendance\AttendanceReports;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceReportsController
{
    public function __construct(private readonly AttendanceReports $reports) {}

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request);
    }

    public function student(Request $request, int $id): JsonResponse
    {
        return $this->respond($request, $id);
    }

    private function respond(Request $request, ?int $id = null): JsonResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 401);
        AttendanceAccess::require($actor, 'attendance.reports');

        $dateRules = ['date_format:Y-m-d', 'after_or_equal:1900-01-01'];
        $filters = $request->validate([
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'section_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'month' => ['sometimes', 'required', 'prohibits:from,to', 'regex:/\A(?:19[0-9]{2}|[2-9][0-9]{3})-(?:0[1-9]|1[0-2])\z/'],
            'from' => ['required_with:to', ...$dateRules],
            'to' => ['required_with:from', ...$dateRules, 'after_or_equal:from'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(['data' => $this->reports->read($actor, $filters, $id)]);
    }
}
