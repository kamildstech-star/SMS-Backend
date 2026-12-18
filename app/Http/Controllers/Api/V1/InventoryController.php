<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Inventory\InventoryCatalog;
use App\Domain\Inventory\InventoryLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InventoryController
{
    public function __construct(private readonly InventoryCatalog $catalog, private readonly InventoryLedger $ledger) {}

    public function index(Request $r, string $resource): JsonResponse
    {
        return response()->json($this->catalog->records($r->user(), $resource, $r->query()));
    }

    public function create(Request $r, string $resource): JsonResponse
    {
        return response()->json(['data' => $this->catalog->save($r->user(), $resource, null, $r->all())], 201);
    }

    public function update(Request $r, string $resource, int $id): JsonResponse
    {
        return response()->json(['data' => $this->catalog->save($r->user(), $resource, $id, $r->all())]);
    }

    public function stockReport(Request $r): JsonResponse
    {
        return response()->json($this->catalog->stockReport($r->user(), $r->query()));
    }

    public function staffOptions(Request $r): JsonResponse
    {
        return response()->json($this->catalog->staffOptions($r->user(), $r->query()));
    }

    public function moves(Request $r, int $id): JsonResponse
    {
        return response()->json($this->ledger->moves($r->user(), $id, $r->query()));
    }

    public function move(Request $r, int $id): JsonResponse
    {
        return $this->write($this->ledger->move($r->user(), $id, $r->all()));
    }

    public function history(Request $r, int $id): JsonResponse
    {
        return response()->json($this->ledger->assetHistory($r->user(), $id, $r->query()));
    }

    public function transition(Request $r, int $id): JsonResponse
    {
        return $this->write($this->ledger->transition($r->user(), $id, $r->all()));
    }

    private function write(array $result): JsonResponse
    {
        return response()->json(['data' => $result['data']], $result['created'] ? 201 : 200);
    }
}
