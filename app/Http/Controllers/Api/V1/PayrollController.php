<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeePdf;
use App\Domain\Payroll\PayrollCatalog;
use App\Domain\Payroll\PayrollLedger;
use App\Domain\Payroll\PayrollLedgerRead;
use App\Domain\Payroll\PayrollRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class PayrollController
{
    public function __construct(private readonly PayrollCatalog $catalog, private readonly PayrollRuns $runs) {}

    public function options(Request $request): JsonResponse
    {
        return $this->data($this->catalog->options($request->user(), $request->query()));
    }

    public function components(Request $request): JsonResponse
    {
        return response()->json($this->catalog->components($request->user(), $request->query()));
    }

    public function createComponent(Request $request): JsonResponse
    {
        return $this->data($this->catalog->saveComponent($request->user(), null, $request->all()), 201);
    }

    public function updateComponent(Request $request, int $id): JsonResponse
    {
        return $this->data($this->catalog->saveComponent($request->user(), $id, $request->all()));
    }

    public function structures(Request $request): JsonResponse
    {
        return response()->json($this->catalog->structures($request->user(), $request->query()));
    }

    public function createStructure(Request $request): JsonResponse
    {
        return $this->created($this->catalog->storeStructure($request->user(), $request->all()));
    }

    public function runs(Request $request): JsonResponse
    {
        return response()->json($this->runs->index($request->user(), $request->query()));
    }

    public function generate(Request $request): JsonResponse
    {
        return $this->created($this->runs->generate($request->user(), $request->all()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->data($this->runs->show($request->user(), $id));
    }

    public function transition(Request $request, int $id, string $action): JsonResponse
    {
        return $this->data($this->runs->transition($request->user(), $id, $action, $request->all()));
    }

    public function payslip(Request $request, int $id, FeePdf $pdf): Response
    {
        $actor = $request->user();
        $record = $this->runs->payslip($actor, $id);
        $reconciliation = $record['uses_extended_settlement'] && $actor->allows(PayrollLedger::VIEW)
            ? PayrollLedgerRead::summary((int) $actor->school_id, $id) : null;
        $money = static fn (int $amount): string => 'PKR '.number_format(intdiv($amount, 100)).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
        $content = $pdf->render(view('payroll.payslip', ['record' => $record, 'money' => $money, 'reconciliation' => $reconciliation])->render());
        $filename = 'payslip-'.$record['month'].'-'.$record['id'].'.pdf';

        return response($content, headers: ['Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive']);
    }

    public function report(Request $request): JsonResponse
    {
        return $this->data($this->runs->report($request->user(), $request->query()));
    }

    private function created(array $result): JsonResponse
    {
        return $this->data($result['data'], $result['created'] ? 201 : 200);
    }

    private function data(array $record, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $record], $status);
    }
}
