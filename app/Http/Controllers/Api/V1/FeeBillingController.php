<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeeBillingData;
use App\Domain\Fees\FeeCatalog;
use App\Domain\Fees\MonthlyFees;
use App\Domain\Students\StudentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FeeBillingController
{
    public function __construct(private readonly FeeCatalog $catalog, private readonly MonthlyFees $monthly) {}

    public function heads(Request $request): JsonResponse
    {
        FeeBillingData::authorize($request->user());

        return response()->json($this->catalog->heads($request->user(), $this->filters($request)));
    }

    public function createHead(Request $request): JsonResponse
    {
        return $this->data($this->catalog->head($request->user(), null, $request->all()), 201);
    }

    public function updateHead(Request $request, int $id): JsonResponse
    {
        return $this->data($this->catalog->head($request->user(), $id, $request->all()));
    }

    public function structures(Request $request): JsonResponse
    {
        FeeBillingData::authorize($request->user());

        return response()->json($this->catalog->structures($request->user(), $this->filters($request, ['year_id' => ['integer', 'min:1']])));
    }

    public function structure(Request $request, int $id): JsonResponse
    {
        return $this->data($this->catalog->structure($request->user(), $id));
    }

    public function createStructure(Request $request): JsonResponse
    {
        return $this->data($this->catalog->createStructure($request->user(), $request->all()), 201);
    }

    public function assignments(Request $request): JsonResponse
    {
        FeeBillingData::authorize($request->user());

        return response()->json($this->catalog->directives($request->user(), $this->filters($request, ['enrollment_id' => ['integer', 'min:1']]), false));
    }

    public function createAssignment(Request $request): JsonResponse
    {
        return $this->data($this->catalog->directive($request->user(), $request->all(), false), 201);
    }

    public function concessions(Request $request): JsonResponse
    {
        FeeBillingData::authorize($request->user());

        return response()->json($this->catalog->directives($request->user(), $this->filters($request, ['enrollment_id' => ['integer', 'min:1']]), true));
    }

    public function createConcession(Request $request): JsonResponse
    {
        return $this->data($this->catalog->directive($request->user(), $request->all(), true), 201);
    }

    public function invoices(Request $request): JsonResponse
    {
        FeeBillingData::authorize($request->user());

        return response()->json($this->monthly->invoices($request->user(), $this->filters($request, [
            'year_id' => ['integer', 'min:1'], 'student_id' => ['integer', 'min:1'], 'month' => ['date_format:Y-m'],
            'balance_status' => ['in:paid,outstanding'],
        ])));
    }

    public function invoice(Request $request, int $id): JsonResponse
    {
        return $this->data($this->monthly->invoice($request->user(), $id));
    }

    public function generate(Request $request): JsonResponse
    {
        $data = $this->monthly->generate($request->user(), $request->all());

        return $this->data($data, $request->input('mode') === 'issue' && ! $data['replayed'] ? 201 : 200);
    }

    public function lateFee(Request $request, int $id): JsonResponse
    {
        FeeBillingData::authorize($request->user(), 'fees.generate');
        StudentData::validate($request->all(), []);

        return $this->data($this->monthly->lateFee($request->user(), $id));
    }

    private function filters(Request $request, array $extra = []): array
    {
        $rules = ['page' => ['integer', 'between:1,1000000'], 'per_page' => ['integer', 'between:1,100'],
            'q' => ['nullable', 'string', 'max:100']] + $extra;
        $input = $request->validate(array_map(fn ($r) => ['sometimes', ...$r], $rules));
        foreach ($input as $key => &$value) {
            if (str_ends_with($key, '_id')) {
                $value = (int) $value;
            }
        }

        return $input;
    }

    private function data(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
