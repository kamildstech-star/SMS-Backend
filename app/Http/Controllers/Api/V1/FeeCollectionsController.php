<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeeAccess;
use App\Domain\Fees\FeeCashierShifts;
use App\Domain\Fees\FeeCollections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FeeCollectionsController
{
    public function __construct(
        private readonly FeeCollections $collections,
        private readonly FeeCashierShifts $shifts,
    ) {}

    public function payments(Request $request): JsonResponse
    {
        FeeAccess::require($request->user(), 'fees.view');
        $filters = $request->validate(self::paging() + [
            'student_id' => ['sometimes', 'integer', 'min:1'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'method' => ['sometimes', 'in:cash,bank'],
        ]);

        return response()->json($this->collections->payments($request->user(), $filters));
    }

    public function payment(Request $request, int $id): JsonResponse
    {
        return $this->result($this->collections->payment($request->user(), $id));
    }

    public function postPayment(Request $request): JsonResponse
    {
        return $this->result($this->collections->postPayment($request->user(), $request->all()), 201);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        return $this->result($this->collections->reverse($request->user(), $id, $request->all()), 201);
    }

    public function adjustments(Request $request): JsonResponse
    {
        FeeAccess::require($request->user(), 'fees.view');
        $filters = $request->validate(self::paging() + ['invoice_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($this->collections->adjustments($request->user(), $filters));
    }

    public function adjust(Request $request): JsonResponse
    {
        return $this->result($this->collections->adjust($request->user(), $request->all()), 201);
    }

    public function refunds(Request $request): JsonResponse
    {
        FeeAccess::require($request->user(), 'fees.view');
        $filters = $request->validate(self::paging() + [
            'payment_id' => ['sometimes', 'integer', 'min:1'], 'status' => ['sometimes', 'in:requested,approved,rejected,settled'],
        ]);

        return response()->json($this->collections->refunds($request->user(), $filters));
    }

    public function requestRefund(Request $request): JsonResponse
    {
        return $this->result($this->collections->requestRefund($request->user(), $request->all()), 201);
    }

    public function refundAction(Request $request, int $id, string $action): JsonResponse
    {
        return $this->result($action === 'settle'
            ? $this->collections->settleRefund($request->user(), $id, $request->all())
            : $this->collections->reviewRefund($request->user(), $id, $action, $request->all()));
    }

    public function shifts(Request $request): JsonResponse
    {
        FeeAccess::require($request->user(), 'fees.view');
        $filters = $request->validate(self::paging() + [
            'date' => ['sometimes', 'date_format:Y-m-d'], 'status' => ['sometimes', 'in:open,closed'], 'own' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->shifts->list($request->user(), $filters));
    }

    public function openShift(Request $request): JsonResponse
    {
        $data = $this->shifts->open($request->user(), $request->all());

        return $this->result($data, 201);
    }

    public function closeShift(Request $request, int $id): JsonResponse
    {
        return $this->result($this->shifts->close($request->user(), $id, $request->all()));
    }

    private function result(array $data, int $freshStatus = 200): JsonResponse
    {
        return response()->json(['data' => $data], ($data['replayed'] ?? false) ? 200 : $freshStatus);
    }

    private static function paging(): array
    {
        return ['page' => ['sometimes', 'integer', 'between:1,1000000'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
    }
}
