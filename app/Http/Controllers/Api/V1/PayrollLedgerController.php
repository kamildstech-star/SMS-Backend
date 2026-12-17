<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Payroll\PayrollLedger;
use App\Domain\Payroll\PayrollLedgerRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PayrollLedgerController
{
    public function __construct(private readonly PayrollLedger $ledger, private readonly PayrollLedgerRead $reads) {}

    public function run(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->reads->run($request->user(), $id)]);
    }

    public function report(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reads->report($request->user(), $request->query())]);
    }

    public function advances(Request $request): JsonResponse
    {
        return response()->json($this->reads->advances($request->user(), $request->query()));
    }

    public function recordAdvance(Request $request): JsonResponse
    {
        return $this->created($this->ledger->recordAdvance($request->user(), $request->all()));
    }

    public function requestAdjustment(Request $request, int $id): JsonResponse
    {
        return $this->created($this->ledger->requestAdjustment($request->user(), $id, $request->all()));
    }

    public function decision(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->ledger->decision($request->user(), $id, $request->all())]);
    }

    public function settle(Request $request, int $id): JsonResponse
    {
        return $this->created($this->ledger->settle($request->user(), $id, $request->all()));
    }

    private function created(array $result): JsonResponse
    {
        return response()->json(['data' => $result['data']], $result['created'] ? 201 : 200);
    }
}
