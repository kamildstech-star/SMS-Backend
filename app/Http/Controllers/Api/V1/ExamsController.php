<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Exams\ExamCatalog;
use App\Domain\Exams\ExamResults;
use App\Domain\Exams\ExamWorkflow;
use App\Domain\Fees\FeePdf;
use App\Domain\Students\StudentData;
use Illuminate\Http\Request;

final class ExamsController
{
    public function __construct(private ExamCatalog $catalog, private ExamWorkflow $workflow, private ExamResults $results) {}

    public function index(Request $request)
    {
        return response()->json($this->catalog->index($request->user(), $request->query()));
    }

    public function options(Request $request)
    {
        return $this->json($this->catalog->options($request->user()));
    }

    public function types(Request $request)
    {
        return $this->json($this->catalog->types($request->user()));
    }

    public function createType(Request $request)
    {
        return $this->json($this->catalog->type($request->user(), null, $request->all()), 201);
    }

    public function updateType(Request $request, int $id)
    {
        return $this->json($this->catalog->type($request->user(), $id, $request->all()));
    }

    public function create(Request $request)
    {
        return $this->json($this->catalog->create($request->user(), $request->all()), 201);
    }

    public function detail(Request $request, int $id)
    {
        return $this->json($this->catalog->detail($request->user(), $id));
    }

    public function addSubject(Request $request, int $id)
    {
        return $this->json($this->workflow->configure($request->user(), $id, null, $request->all()), 201);
    }

    public function editSubject(Request $request, int $id, int $subject)
    {
        return $this->json($this->workflow->configure($request->user(), $id, $subject, $request->all()));
    }

    public function removeSubject(Request $request, int $id, int $subject)
    {
        return $this->json($this->workflow->configure($request->user(), $id, $subject, $request->all(), remove: true));
    }

    public function marks(Request $request, int $id)
    {
        return $this->json($this->workflow->mark($request->user(), $id, $request->all()));
    }

    public function transition(Request $request, int $id, string $action)
    {
        return $this->json($this->workflow->action($request->user(), $id, $action, $request->all()));
    }

    public function results(Request $request, int $id)
    {
        return $this->json($this->results->forExam($request->user(), $id, $this->revision($request)));
    }

    public function student(Request $request, int $student)
    {
        return $this->json($this->results->student($request->user(), $student));
    }

    public function reportCard(Request $request, int $id, int $student, FeePdf $pdf)
    {
        [$exam, $result] = $this->results->card($request->user(), $id, $student, $this->revision($request));
        $bytes = $pdf->render(view('exams.report-card', ['exam' => $exam, 'result' => $result])->render());

        return response($bytes, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="report-card-'.$exam->id.'-'.$student.'-r'.$result['revision'].'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function revision(Request $request): ?int
    {
        $d = StudentData::validate($request->query(), ['revision' => ['sometimes', 'integer', 'between:1,4294967295']]);

        return isset($d['revision']) ? (int) $d['revision'] : null;
    }

    private function json(array $value, int $status = 200)
    {
        return response()->json(['data' => $value], $status);
    }
}
