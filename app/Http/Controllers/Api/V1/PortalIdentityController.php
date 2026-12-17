<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Portal\PortalIdentities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PortalIdentityController
{
    public function __construct(private readonly PortalIdentities $links) {}

    public function index(Request $request): JsonResponse
    {
        return $this->json($this->links->list($request->user(), $request->query()));
    }

    public function options(Request $request): JsonResponse
    {
        return $this->json($this->links->options($request->user(), $request->query()));
    }

    public function verify(Request $request): JsonResponse
    {
        return $this->json($this->links->verify($request->user(), $request->all()), 201);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        return $this->json($this->links->revoke($request->user(), $id, $request->all()));
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status, ['Cache-Control' => 'private, no-store']);
    }
}
