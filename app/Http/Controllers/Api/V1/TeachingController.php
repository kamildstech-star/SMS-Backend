<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Students\StudentData;
use App\Domain\Teaching\Homework;
use App\Domain\Teaching\HomeworkFiles;
use App\Domain\Teaching\TeacherWorkspace;
use App\Domain\Teaching\Timetable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TeachingController
{
    public function __construct(
        private readonly Timetable $timetable,
        private readonly Homework $homework,
        private readonly HomeworkFiles $files,
        private readonly TeacherWorkspace $workspace,
    ) {}

    public function options(Request $r): JsonResponse
    {
        return $this->data($this->timetable->options($r->user(), $r->query()));
    }

    public function timetable(Request $r): JsonResponse
    {
        return $this->data($this->timetable->list($r->user(), $r->query()));
    }

    public function createRoom(Request $r): JsonResponse
    {
        return $this->data($this->timetable->saveResource($r->user(), false, null, $r->all()), 201);
    }

    public function updateRoom(Request $r, int $id): JsonResponse
    {
        return $this->data($this->timetable->saveResource($r->user(), false, $id, $r->all()));
    }

    public function createPeriod(Request $r): JsonResponse
    {
        return $this->data($this->timetable->saveResource($r->user(), true, null, $r->all()), 201);
    }

    public function updatePeriod(Request $r, int $id): JsonResponse
    {
        return $this->data($this->timetable->saveResource($r->user(), true, $id, $r->all()));
    }

    public function createSlot(Request $r): JsonResponse
    {
        return $this->data($this->timetable->save($r->user(), null, $r->all()), 201);
    }

    public function updateSlot(Request $r, int $id): JsonResponse
    {
        return $this->data($this->timetable->save($r->user(), $id, $r->all()));
    }

    public function deleteSlot(Request $r, int $id): JsonResponse
    {
        $this->timetable->delete($r->user(), $id, $r->all());

        return $this->data(null);
    }

    public function substitute(Request $r, int $id): JsonResponse
    {
        return $this->data($this->timetable->substitute($r->user(), $id, $r->all(), $r->isMethod('delete')));
    }

    public function homework(Request $r): JsonResponse
    {
        return $this->data($this->homework->list($r->user(), $r->query()));
    }

    public function showHomework(Request $r, int $id): JsonResponse
    {
        return $this->data($this->homework->show($r->user(), $id));
    }

    public function createHomework(Request $r): JsonResponse
    {
        return $this->data($this->homework->save($r->user(), null, $r->all()), 201);
    }

    public function updateHomework(Request $r, int $id): JsonResponse
    {
        return $this->data($this->homework->save($r->user(), $id, $r->all()));
    }

    public function publish(Request $r, int $id): JsonResponse
    {
        return $this->data($this->homework->transition($r->user(), $id, $r->all(), true));
    }

    public function close(Request $r, int $id): JsonResponse
    {
        return $this->data($this->homework->transition($r->user(), $id, $r->all(), false));
    }

    public function upload(Request $r, int $id): JsonResponse
    {
        $d = StudentData::validate($r->all(), ['expected_version' => StudentData::id(), 'file' => ['required', 'file', 'max:5120']]);

        return $this->data($this->files->upload($r->user(), $id, $d['expected_version'], $d['file']), 201);
    }

    public function download(Request $r, int $id, int $attachment): StreamedResponse
    {
        return $this->files->download($r->user(), $id, $attachment);
    }

    public function deleteAttachment(Request $r, int $id, int $attachment): JsonResponse
    {
        $d = StudentData::validate($r->all(), ['expected_version' => StudentData::id()]);

        return $this->data($this->files->delete($r->user(), $id, $attachment, $d['expected_version']));
    }

    public function submissions(Request $r, int $id): JsonResponse
    {
        return $this->data($this->homework->submissions($r->user(), $id));
    }

    public function receive(Request $r, int $id, int $student): JsonResponse
    {
        return $this->data($this->homework->record($r->user(), $id, $student, $r->all()));
    }

    public function workspace(Request $r): JsonResponse
    {
        return $this->data($this->workspace->show($r->user(), $r->query()));
    }

    private function data(?array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
