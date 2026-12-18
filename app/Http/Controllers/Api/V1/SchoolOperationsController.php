<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Operations\OperatingExpenses;
use App\Domain\Operations\SchoolOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SchoolOperationsController
{
    public function __construct(private readonly OperatingExpenses $expenses, private readonly SchoolOperations $operations) {}

    public function categories(Request $request): JsonResponse
    {
        return response()->json($this->expenses->categories($request->user(), $request->query()));
    }

    public function expenseVendors(Request $request): JsonResponse
    {
        return response()->json($this->expenses->vendors($request->user(), $request->query()));
    }

    public function createCategory(Request $request): JsonResponse
    {
        return $this->data($this->expenses->saveCategory($request->user(), null, $request->all()), 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        return $this->data($this->expenses->saveCategory($request->user(), $id, $request->all()));
    }

    public function expenses(Request $request): JsonResponse
    {
        return response()->json($this->expenses->entries($request->user(), $request->query()));
    }

    public function report(Request $request): JsonResponse
    {
        return $this->data($this->expenses->report($request->user(), $request->query()));
    }

    public function submitExpense(Request $request): JsonResponse
    {
        $r = $this->expenses->submit($request->user(), null, $request->all());

        return $this->data($r['row'], $r['created'] ? 201 : 200);
    }

    public function submitReversal(Request $request, int $id): JsonResponse
    {
        $r = $this->expenses->submit($request->user(), $id, $request->all());

        return $this->data($r['row'], $r['created'] ? 201 : 200);
    }

    public function decideExpense(Request $request, int $id): JsonResponse
    {
        return $this->data($this->expenses->decide($request->user(), $id, $request->all()));
    }

    public function events(Request $request): JsonResponse
    {
        return response()->json($this->operations->events($request->user(), $request->query()));
    }

    public function createEvent(Request $request): JsonResponse
    {
        return $this->data($this->operations->saveEvent($request->user(), null, $request->all()), 201);
    }

    public function updateEvent(Request $request, int $id): JsonResponse
    {
        return $this->data($this->operations->saveEvent($request->user(), $id, $request->all()));
    }

    public function cancelEvent(Request $request, int $id): JsonResponse
    {
        return $this->data($this->operations->cancel($request->user(), $id, $request->all()));
    }

    public function pupils(Request $request): JsonResponse
    {
        return response()->json($this->operations->pupilOptions($request->user(), $request->query()));
    }

    public function cases(Request $request): JsonResponse
    {
        return response()->json($this->operations->cases($request->user(), $request->query()));
    }

    public function disciplineDetail(Request $request, int $id): JsonResponse
    {
        return response()->json($this->operations->detail($request->user(), $id, $request->query()));
    }

    public function createCase(Request $request): JsonResponse
    {
        return $this->data($this->operations->createCase($request->user(), $request->all()), 201);
    }

    public function transitionCase(Request $request, int $id): JsonResponse
    {
        return $this->data($this->operations->transitionCase($request->user(), $id, $request->all()));
    }

    private function data(array $row, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $row], $status);
    }
}
