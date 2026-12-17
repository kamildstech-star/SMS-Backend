<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\HR\HrLeavePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HrLeavePolicyController
{
    public function __construct(private readonly HrLeavePolicy $policy) {}

    public function policies(Request $request): JsonResponse
    {
        return response()->json($this->policy->policies($request->user(), $request->query()));
    }

    public function createPolicy(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->policy->createPolicy($request->user(), $request->all())], 201);
    }

    public function grants(Request $request): JsonResponse
    {
        return response()->json($this->policy->grants($request->user(), $request->query()));
    }

    public function setGrant(Request $request): JsonResponse
    {
        $result = $this->policy->setGrant($request->user(), $request->all());

        return response()->json(['data' => $result['data']], $result['created'] ? 201 : 200);
    }
}
