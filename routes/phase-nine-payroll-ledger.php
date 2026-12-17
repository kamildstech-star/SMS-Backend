<?php

use App\Http\Controllers\Api\V1\PayrollLedgerController;
use App\Http\Middleware\PrivateFinanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('payroll')->middleware(PrivateFinanceResponse::class)->controller(PayrollLedgerController::class)->group(function (): void {
    $id = '[1-9][0-9]{0,17}';
    Route::get('ledger', 'report');
    Route::get('advances', 'advances');
    Route::post('advances', 'recordAdvance');
    Route::get('runs/{id}/ledger', 'run')->where('id', $id);
    Route::post('runs/{id}/adjustments', 'requestAdjustment')->where('id', $id);
    Route::post('adjustments/{id}/decision', 'decision')->where('id', $id);
    Route::post('runs/{id}/settlements', 'settle')->where('id', $id);
});
