<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\StudentIntake\DocumentOwner;
use App\Domain\StudentIntake\PrivateDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PhaseThreeDocumentsController
{
    public function __construct(private readonly PrivateDocuments $documents) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $owner = $this->owner($request);
        $this->documents->authorize($request->user(), $owner);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return response()->json($this->documents->page($request->user(), $owner, $id,
            (int) ($filters['per_page'] ?? 30), (int) ($filters['page'] ?? 1)));
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $owner = $this->owner($request);
        $this->documents->authorize($request->user(), $owner, write: true);
        $input = $request->validate([
            'kind' => ['required', Rule::in(PrivateDocuments::KINDS)],
            'file' => ['required', 'file', 'max:'.PrivateDocuments::MAX_KIB],
        ]);

        return response()->json(['data' => $this->documents->upload($request->user(), $owner, $id, $input['kind'], $input['file'])], 201);
    }

    public function download(Request $request, int $id, int $docId): StreamedResponse
    {
        return $this->documents->download($request->user(), $this->owner($request), $id, $docId);
    }

    private function owner(Request $request): DocumentOwner
    {
        return DocumentOwner::from($request->route('document_owner'));
    }
}
