<?php

use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Middleware\PrivateFinanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('inventory')->middleware(PrivateFinanceResponse::class)->group(function (): void {
    $id = '[1-9][0-9]{0,17}';
    Route::get('/reports/stock', [InventoryController::class, 'stockReport']);
    Route::get('/staff-options', [InventoryController::class, 'staffOptions']);
    Route::get('/items/{id}/movements', [InventoryController::class, 'moves'])->where('id', $id);
    Route::post('/items/{id}/movements', [InventoryController::class, 'move'])->where('id', $id);
    Route::get('/assets/{id}/history', [InventoryController::class, 'history'])->where('id', $id);
    Route::post('/assets/{id}/actions', [InventoryController::class, 'transition'])->where('id', $id);
    Route::get('/{resource}', [InventoryController::class, 'index'])->where('resource', 'vendors|items|assets|categories');
    Route::post('/{resource}', [InventoryController::class, 'create'])->where('resource', 'vendors|items|assets|categories');
    Route::patch('/{resource}/{id}', [InventoryController::class, 'update'])->where(['resource' => 'vendors|items|assets|categories', 'id' => $id]);
});
