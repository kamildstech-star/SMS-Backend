<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicListFilters;
use App\Domain\Academics\AcademicResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AcademicsController
{
    public function __construct(private readonly AcademicCatalog $catalog) {}

    public function summary(Request $request): JsonResponse
    {
        $this->catalog->authorize($request->user());

        return response()->json(['data' => ['current_year_id' => $this->catalog->currentYear($request->user()->school_id)]]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->catalog->authorize($request->user());
        $resource = $this->resource($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['sometimes', 'required', 'string', Rule::in(AcademicListFilters::statuses($resource))],
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);

        return response()->json($this->catalog->page($request->user(), $resource, $filters));
    }

    public function accountOptions(Request $request): JsonResponse
    {
        $this->catalog->authorize($request->user(), AcademicCatalog::MANAGE);
        $filters = $request->validate([
            'staff_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);

        return response()->json($this->catalog->accountOptions($request->user(), $filters));
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->show($request->user(), $this->resource($request), $this->id($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->save($request->user(), $this->resource($request), null, $request->all())], 201);
    }

    public function update(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->save($request->user(), $this->resource($request), $this->id($request), $request->all())]);
    }

    public function activate(Request $request): JsonResponse
    {
        $this->catalog->authorize($request->user(), AcademicCatalog::ACTIVATE);
        $input = $request->validate(['expected_current_year_id' => ['present', 'nullable', 'integer', 'min:1']]);
        $expected = $input['expected_current_year_id'];

        return response()->json(['data' => $this->catalog->activate($request->user(), $this->id($request), $expected === null ? null : (int) $expected)]);
    }

    public function close(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->close($request->user(), $this->id($request))]);
    }

    private function resource(Request $request): AcademicResource
    {
        return AcademicResource::tryFrom((string) $request->route('resource')) ?? abort(404);
    }

    private function id(Request $request): int
    {
        return (int) $request->route('id');
    }
}
