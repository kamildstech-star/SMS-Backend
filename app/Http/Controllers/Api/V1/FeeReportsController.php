<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeePdf;
use App\Domain\Fees\FeeReports;
use App\Models\School;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class FeeReportsController
{
    public function __construct(private readonly FeeReports $reports, private readonly FeePdf $pdf) {}

    public function dashboard(Request $request): JsonResponse
    {
        $school = $this->school($request);
        $filters = $request->validate($this->invoiceFilters());

        return response()->json(['data' => $this->reports->dashboard($school, $filters)]);
    }

    public function defaulters(Request $request): JsonResponse
    {
        $school = $this->school($request);
        $filters = $request->validate([...$this->invoiceFilters(), ...$this->pageFilters()]);

        return response()->json($this->reports->defaulters($school, $filters));
    }

    public function ledger(Request $request): JsonResponse
    {
        $school = $this->school($request);
        $filters = $request->validate([
            ...$this->pageFilters(),
            'student_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json($this->reports->ledger($school, $filters));
    }

    public function collections(Request $request): JsonResponse
    {
        $school = $this->school($request);
        $dateRules = ['date_format:Y-m-d', 'after_or_equal:1900-01-01'];
        $filters = $request->validate([
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'date' => ['sometimes', 'required', 'prohibits:from,to', ...$dateRules],
            'from' => ['required_with:to', ...$dateRules],
            'to' => ['required_with:from', ...$dateRules, 'after_or_equal:from'],
        ]);

        return response()->json(['data' => $this->reports->collections($school, $filters)]);
    }

    public function challan(Request $request, int $id): Response
    {
        return $this->printPage('challan', $this->reports->challan($this->school($request), $id));
    }

    public function receipt(Request $request, int $id): Response
    {
        return $this->printPage('receipt', $this->reports->receipt($this->school($request), $id));
    }

    public function invoicePdf(Request $request, int $id): Response
    {
        return $this->pdfPage('invoice', $this->reports->challan($this->school($request), $id, withEarlier: false));
    }

    public function challanPdf(Request $request, int $id): Response
    {
        return $this->pdfPage('challan', $this->reports->challan($this->school($request), $id));
    }

    public function receiptPdf(Request $request, int $id): Response
    {
        return $this->pdfPage('receipt', $this->reports->receipt($this->school($request), $id));
    }

    private function school(Request $request): School
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $user->allows('fees.view'), 403, 'You do not have access to fee records.');

        return $user->school;
    }

    private function invoiceFilters(): array
    {
        return [
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'month' => ['sometimes', 'required', 'regex:/\A[1-9][0-9]{3}-(?:0[1-9]|1[0-2])\z/'],
        ];
    }

    private function pageFilters(): array
    {
        return [
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function printPage(string $document, array $data): Response
    {
        return response()->view('fees.'.$document, $data + $this->documentFormat(false), headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }

    private function pdfPage(string $document, array $data): Response
    {
        $record = $data['record'];
        $reference = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) ($record->invoice_no ?? $record->receipt_no));
        $filename = $document.'-'.$reference.'.pdf';
        $html = view('fees.'.$document, $data + $this->documentFormat(true))->render();

        return response($this->pdf->render($html), headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }

    private function documentFormat(bool $forPdf): array
    {
        return [
            'forPdf' => $forPdf,
            'money' => static function (int|string $amount): string {
                $value = (int) $amount;
                $units = strrev(implode(',', str_split(strrev((string) intdiv(abs($value), 100)), 3)));

                return ($value < 0 ? '-PKR ' : 'PKR ').$units.'.'.str_pad((string) (abs($value) % 100), 2, '0', STR_PAD_LEFT);
            },
        ];
    }
}
