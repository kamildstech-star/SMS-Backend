<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\HR\HrAttendance;
use App\Domain\HR\HrDirectory;
use App\Domain\HR\HrLeave;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrController
{
    public function __construct(private readonly HrDirectory $directory, private readonly HrAttendance $attendance, private readonly HrLeave $leave) {}

    public function catalog(Request $request, string $catalog): JsonResponse
    {
        return $this->data($this->directory->catalog($request->user(), $catalog));
    }

    public function createCatalog(Request $request, string $catalog): JsonResponse
    {
        return $this->data($this->directory->saveCatalog($request->user(), $catalog, null, $request->all()), 201);
    }

    public function updateCatalog(Request $request, string $catalog, int $id): JsonResponse
    {
        return $this->data($this->directory->saveCatalog($request->user(), $catalog, $id, $request->all()));
    }

    public function staff(Request $request): JsonResponse
    {
        return response()->json($this->directory->staff($request->user(), $request->query()));
    }

    public function createStaff(Request $request): JsonResponse
    {
        return $this->data($this->directory->saveStaff($request->user(), null, $request->all()), 201);
    }

    public function updateStaff(Request $request, int $id): JsonResponse
    {
        return $this->data($this->directory->saveStaff($request->user(), $id, $request->all()));
    }

    public function attendance(Request $request): JsonResponse
    {
        return response()->json($this->attendance->list($request->user(), $request->query()));
    }

    public function createAttendance(Request $request): JsonResponse
    {
        return $this->data($this->attendance->create($request->user(), $request->all()), 201);
    }

    public function correctAttendance(Request $request, int $id): JsonResponse
    {
        return $this->data($this->attendance->correct($request->user(), $id, $request->all()));
    }

    public function leave(Request $request): JsonResponse
    {
        return response()->json($this->leave->list($request->user(), $request->query()));
    }

    public function requestLeave(Request $request): JsonResponse
    {
        return $this->data($this->leave->create($request->user(), $request->all()), 201);
    }

    public function reviewLeave(Request $request, int $id): JsonResponse
    {
        return $this->data($this->leave->review($request->user(), $id, $request->all()));
    }

    private function data(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
