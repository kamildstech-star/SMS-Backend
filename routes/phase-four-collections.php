<?php

use App\Http\Controllers\Api\V1\FeeCollectionsController;
use Illuminate\Support\Facades\Route;

$id = '[1-9][0-9]{0,17}';
Route::controller(FeeCollectionsController::class)->group(function () use ($id): void {
    Route::get('/fee-payments', 'payments');
    Route::post('/fee-payments', 'postPayment');
    Route::get('/fee-payments/{id}', 'payment')->where('id', $id);
    Route::post('/fee-payments/{id}/reverse', 'reverse')->where('id', $id);
    Route::get('/fee-adjustments', 'adjustments');
    Route::post('/fee-adjustments', 'adjust');
    Route::get('/fee-refunds', 'refunds');
    Route::post('/fee-refunds', 'requestRefund');
    Route::post('/fee-refunds/{id}/{action}', 'refundAction')->where(['id' => $id, 'action' => 'approve|reject|settle']);
    Route::get('/fees/shifts', 'shifts');
    Route::post('/fees/shifts', 'openShift');
    Route::post('/fees/shifts/{id}/close', 'closeShift')->where('id', $id);
});
