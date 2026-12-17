<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Portal\PortalNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PortalNotificationsController
{
    public function __construct(private readonly PortalNotifications $notifications) {}

    public function preferences(Request $r): JsonResponse
    {
        return $this->data($this->notifications->preferences($r->user()));
    }

    public function updatePreferences(Request $r): JsonResponse
    {
        return $this->data($this->notifications->updatePreferences($r->user(), $r->all()));
    }

    public function index(Request $r): JsonResponse
    {
        return $this->data($this->notifications->feed($r->user()));
    }

    public function read(Request $r, int $id): JsonResponse
    {
        return $this->data($this->notifications->read($r->user(), $id));
    }

    public function templates(Request $r): JsonResponse
    {
        return $this->data($this->notifications->templates($r->user()));
    }

    public function saveTemplate(Request $r): JsonResponse
    {
        return $this->data($this->notifications->saveTemplate($r->user(), $r->all()));
    }

    public function events(Request $r): JsonResponse
    {
        return $this->data($this->notifications->events($r->user()));
    }

    private function data(array $data): JsonResponse
    {
        return response()->json(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }
}
