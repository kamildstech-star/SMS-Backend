<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeePdf;
use App\Domain\Fees\FeeReports;
use App\Domain\Portal\PortalAccess;
use App\Domain\Portal\PortalDashboard;
use App\Domain\Students\StudentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PortalReadController
{
    public function __construct(private readonly PortalDashboard $read) {}

    public function children(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => PortalAccess::children($user), 'viewer_kind' => PortalAccess::kind($user)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function dashboard(Request $request, int $student): JsonResponse
    {
        return response()->json(['data' => $this->read->show($request->user(), $student)], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function attendance(Request $request, int $student): JsonResponse
    {
        $input = StudentData::validate($request->query(), ['month' => ['required', 'date_format:Y-m', 'regex:/^[1-9][0-9]{3}-[0-9]{2}$/D']]);

        return response()->json(['data' => $this->read->attendanceHistory($request->user(), $student, $input['month'])],
            200, ['Cache-Control' => 'private, no-store']);
    }

    public function invoice(Request $request, int $student, int $id, FeeReports $reports, FeePdf $pdf): Response
    {
        $actor = $request->user();
        PortalAccess::student($actor, $student);

        return $this->feeDocument('invoice', $id, $reports->challan($actor->school, $id, withEarlier: false, studentId: $student), $pdf);
    }

    public function receipt(Request $request, int $student, int $id, FeeReports $reports, FeePdf $pdf): Response
    {
        $actor = $request->user();
        PortalAccess::student($actor, $student);

        return $this->feeDocument('receipt', $id, $reports->receipt($actor->school, $id, studentId: $student), $pdf);
    }

    private function feeDocument(string $kind, int $id, array $data, FeePdf $pdf): Response
    {
        $format = ['forPdf' => true, 'money' => static function (int|string $amount): string {
            $value = (int) $amount;

            return ($value < 0 ? '-PKR ' : 'PKR ').number_format(intdiv(abs($value), 100), 0, '.', ',')
                .'.'.str_pad((string) (abs($value) % 100), 2, '0', STR_PAD_LEFT);
        }];

        return response($pdf->render(view('fees.'.$kind, $data + $format)->render()), headers: [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Content-Disposition' => 'attachment; filename="'.$kind.'-'.$id.'.pdf"',
        ]);
    }

    public function reportCard(Request $request, int $student, int $exam, FeePdf $pdf): Response
    {
        $input = StudentData::validate($request->query(), ['revision' => ['sometimes', 'integer', 'between:1,4294967295']]);
        [$record, $result] = $this->read->card($request->user(), $student, $exam, isset($input['revision']) ? (int) $input['revision'] : null);
        $bytes = $pdf->render(view('exams.report-card', ['exam' => $record, 'result' => $result])->render());

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="report-card-'.$exam.'-'.$student.'-r'.$result['revision'].'.pdf"']);
    }
}
