<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Library\LibraryDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LibraryController
{
    public function __construct(private readonly LibraryDesk $desk) {}

    public function list(Request $request, string $kind): JsonResponse
    {
        return response()->json($this->desk->list($request->user(), $kind, $request->query()));
    }

    public function createBook(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->desk->book($request->user(), $request->all())], 201);
    }

    public function updateBook(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->desk->book($request->user(), $request->all(), $id)]);
    }

    public function createCopy(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->desk->copy($request->user(), $request->all())], 201);
    }

    public function updateCopy(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->desk->copy($request->user(), $request->all(), $id)]);
    }

    public function savePolicy(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->desk->savePolicy($request->user(), $request->all())], 201);
    }

    public function issue(Request $request): JsonResponse
    {
        $result = $this->desk->issue($request->user(), $request->all());

        return response()->json(['data' => $result['data']], $result['created'] ? 201 : 200);
    }

    public function finish(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->desk->finish($request->user(), $id, $request->all())]);
    }

    public function incident(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->desk->incident($request->user(), $id, $request->all())]);
    }

    public function restoreCopy(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->desk->restoreCopy($request->user(), $id, $request->all())]);
    }
}
