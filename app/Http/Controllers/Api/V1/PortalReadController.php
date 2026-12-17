<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeePdf;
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
