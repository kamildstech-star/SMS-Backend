<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Portal\PortalCommunication;
use App\Domain\Portal\PortalHomework;
use App\Domain\Students\StudentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PortalEngagementController
{
    public function __construct(private readonly PortalHomework $homework, private readonly PortalCommunication $communication) {}

    public function homework(Request $request, int $student): JsonResponse
    {
        return $this->reply($this->homework->assignments($request->user(), $student));
    }

    public function submission(Request $request, int $student, int $id): JsonResponse
    {
        $d = StudentData::validate($request->all(), ['file' => ['required', 'file', 'max:5120']]);

        return $this->reply($this->homework->submit($request->user(), $student, $id, $d['file']), 201);
    }

    public function downloadHomework(Request $request, int $student, int $id, int $attachment): StreamedResponse
    {
        return $this->homework->attachment($request->user(), $student, $id, $attachment);
    }

    public function downloadOwnSubmission(Request $request, int $student, int $id): StreamedResponse
    {
        return $this->homework->learnerFile($request->user(), $student, $id);
    }

    public function portalSubmissions(Request $request, int $id): JsonResponse
    {
        return $this->reply($this->homework->teacherRows($request->user(), $id));
    }

    public function reviewSubmission(Request $request, int $id, int $student): JsonResponse
    {
        return $this->reply($this->homework->review($request->user(), $id, $student, $request->all()));
    }

    public function downloadSubmission(Request $request, int $id, int $student): StreamedResponse
    {
        return $this->homework->teacherFile($request->user(), $id, $student);
    }

    public function care(Request $request, int $student): JsonResponse
    {
        return $this->reply($this->communication->care($request->user(), $student));
    }

    public function requestCare(Request $request, int $student): JsonResponse
    {
        return $this->reply($this->communication->requestCare($request->user(), $student, $request->all()), 201);
    }

    public function officeCare(Request $request): JsonResponse
    {
        return $this->reply($this->communication->officeCare($request->user(), $request->query()));
    }

    public function reviewCare(Request $request, int $id): JsonResponse
    {
        return $this->reply($this->communication->reviewCare($request->user(), $id, $request->all()));
    }

    public function announcements(Request $request): JsonResponse
    {
        return $this->reply($this->communication->announcements($request->user()));
    }

    public function officeAnnouncements(Request $request): JsonResponse
    {
        return $this->reply($this->communication->officeAnnouncements($request->user()));
    }

    public function announcementOptions(Request $request): JsonResponse
    {
        return $this->reply($this->communication->announcementOptions($request->user()));
    }

    public function publishAnnouncement(Request $request): JsonResponse
    {
        return $this->reply($this->communication->publish($request->user(), $request->all()), 201);
    }

    private function reply(array $data, int $code = 200): JsonResponse
    {
        return response()->json(['data' => $data], $code, ['Cache-Control' => 'private, no-store']);
    }
}
