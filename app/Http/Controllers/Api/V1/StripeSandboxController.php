<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Payments\StripeTestPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StripeSandboxController
{
    public function __construct(private readonly StripeTestPayments $payments) {}

    public function history(Request $request, int $student): JsonResponse
    {
        return response()->json(['data' => $this->payments->history($request->user(), $student)]);
    }

    public function start(Request $request, int $student, int $invoice): JsonResponse
    {
        $result = $this->payments->start($request->user(), $student, $invoice, $request->all());

        return response()->json(['data' => $result['item']], $result['created'] ? 201 : 200);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        return response()->json($this->payments->reconciliation($request->user(), $request->query()));
    }

    public function webhook(Request $request): JsonResponse
    {
        $body = $request->getContent();
        abort_if(strlen($body) > 262144, 413, 'Stripe sandbox notification is too large.');
        $this->payments->notification($body, (string) $request->header('Stripe-Signature', ''));

        return response()->json(['received' => true]);
    }
}
