<?php

use App\Http\Controllers\Api\V1\TransportController;
use Illuminate\Support\Facades\Route;

Route::controller(TransportController::class)->prefix('transport')->group(function (): void {
    Route::get('runs', 'runs');
    Route::post('runs', 'createRun');
    Route::post('runs/{id}/end', 'closeRun')->whereNumber('id');
    Route::get('allocations', 'seats');
    Route::post('allocations', 'createSeat');
    Route::post('allocations/{id}/end', 'closeSeat')->whereNumber('id');
    Route::get('enrollments', 'enrollments');
    Route::get('staff', 'staff');
    Route::get('reconciliation', 'reconcile');
    Route::get('finance-options/{kind}', 'reconciliationOptions')->whereIn('kind', ['fee-heads', 'periods']);
    Route::get('{kind}', 'catalog')->whereIn('kind', ['vehicles', 'drivers', 'routes', 'stops']);
    Route::post('{kind}', 'createCatalog')->whereIn('kind', ['vehicles', 'drivers', 'routes', 'stops']);
    Route::patch('{kind}/{id}', 'updateCatalog')->whereIn('kind', ['vehicles', 'drivers', 'routes', 'stops'])->whereNumber('id');
});
