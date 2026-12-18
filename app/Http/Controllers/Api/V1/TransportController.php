<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Transport\TransportCatalog;
use App\Domain\Transport\TransportReconciliation;
use App\Domain\Transport\TransportSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TransportController
{
    public function __construct(private readonly TransportCatalog $catalog, private readonly TransportSchedule $schedule,
        private readonly TransportReconciliation $reconciliation) {}

    public function catalog(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->catalog->list($r->user(), $kind, $r->query()));
    }

    public function createCatalog(Request $r, string $kind): JsonResponse
    {
        return $this->data($this->catalog->save($r->user(), $kind, null, $r->all()), 201);
    }

    public function updateCatalog(Request $r, string $kind, int $id): JsonResponse
    {
        return $this->data($this->catalog->save($r->user(), $kind, $id, $r->all()));
    }

    public function staff(Request $r): JsonResponse
    {
        return response()->json($this->catalog->staff($r->user(), $r->query()));
    }

    public function runs(Request $r): JsonResponse
    {
        return response()->json($this->schedule->runs($r->user(), $r->query()));
    }

    public function createRun(Request $r): JsonResponse
    {
        return $this->data($this->schedule->createRun($r->user(), $r->all()), 201);
    }

    public function closeRun(Request $r, int $id): JsonResponse
    {
        return $this->data($this->schedule->close($r->user(), true, $id, $r->all()));
    }

    public function seats(Request $r): JsonResponse
    {
        return response()->json($this->schedule->seats($r->user(), $r->query()));
    }

    public function createSeat(Request $r): JsonResponse
    {
        return $this->data($this->schedule->createSeat($r->user(), $r->all()), 201);
    }

    public function closeSeat(Request $r, int $id): JsonResponse
    {
        return $this->data($this->schedule->close($r->user(), false, $id, $r->all()));
    }

    public function enrollments(Request $r): JsonResponse
    {
        return response()->json($this->schedule->enrollments($r->user(), $r->query()));
    }

    public function reconciliationOptions(Request $r, string $kind): JsonResponse
    {
        return response()->json($this->reconciliation->options($r->user(), $kind, $r->query()));
    }

    public function reconcile(Request $r): JsonResponse
    {
        return response()->json($this->reconciliation->report($r->user(), $r->query()));
    }

    private function data(array $row, int $code = 200): JsonResponse
    {
        return response()->json(['data' => $row], $code);
    }
}
