<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Promotions\Promotions;
use App\Domain\Students\StudentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PromotionController
{
    public function __construct(private readonly Promotions $promotions) {}

    public function options(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->promotions->options($request->user())]);
    }

    public function candidates(Request $request): JsonResponse
    {
        $data = StudentData::validate($request->query(), ['exam_id' => StudentData::id()]);

        return response()->json(['data' => $this->promotions->candidates($request->user(), $data['exam_id'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->promotions->preview($request->user(), StudentData::validate($request->all(), $this->rules()))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = StudentData::validate($request->all(), $this->rules() + [
            'idempotency_key' => ['required', 'uuid'], 'preview_token' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
        ]);
        [$batch, $created] = $this->promotions->execute($request->user(), $data);

        return response()->json(['data' => $batch], $created ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $data = StudentData::validate($request->query(), [
            'exam_id' => ['sometimes', 'integer', 'min:1'], 'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->promotions->index($request->user(), $data));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->promotions->show($request->user(), $id)]);
    }

    private function rules(): array
    {
        return [
            'exam_id' => StudentData::id(), 'reason' => ['required', 'string', 'max:500'],
            'decisions' => ['required', 'array', 'list', 'min:1', 'max:'.Promotions::LIMIT],
            'decisions.*' => ['required', 'array:student_id,outcome,target_section_id'],
            'decisions.*.student_id' => StudentData::id(),
            'decisions.*.outcome' => ['required', 'in:promote,repeat,graduate'],
            'decisions.*.target_section_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
