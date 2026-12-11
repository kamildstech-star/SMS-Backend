<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attendance\AttendanceRegisters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceRegistersController
{
    public function __construct(private readonly AttendanceRegisters $registers) {}

    public function register(Request $request): JsonResponse
    {
        return $this->data($this->registers->register($request->user(), $request->query()));
    }

    public function sessions(Request $request): JsonResponse
    {
        return response()->json($this->registers->sessions($request->user(), $request->query()));
    }

    public function session(Request $request, int $id): JsonResponse
    {
        return $this->data($this->registers->session($request->user(), $id));
    }

    public function create(Request $request): JsonResponse
    {
        [$data, $created] = $this->registers->create($request->user(), $request->all());

        return $this->data($data, $created ? 201 : 200);
    }

    public function mark(Request $request, int $id): JsonResponse
    {
        return $this->data($this->registers->mark($request->user(), $id, $request->all()));
    }

    public function refresh(Request $request, int $id): JsonResponse
    {
        return $this->data($this->registers->refresh($request->user(), $id, $request->all()));
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        return $this->data($this->registers->submit($request->user(), $id, $request->all()));
    }

    public function lock(Request $request, int $id): JsonResponse
    {
        return $this->data($this->registers->lock($request->user(), $id, $request->all()));
    }

    private function data(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }
}
