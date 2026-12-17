<?php

use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Middleware\PrivateFinanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('payroll')->middleware(PrivateFinanceResponse::class)->controller(PayrollController::class)->group(function (): void {
    $id = '[1-9][0-9]{0,17}';
    Route::get('options', 'options');
    Route::get('components', 'components');
    Route::post('components', 'createComponent');
    Route::patch('components/{id}', 'updateComponent')->where('id', $id);
    Route::get('structures', 'structures');
    Route::post('structures', 'createStructure');
    Route::get('runs', 'runs');
    Route::post('runs', 'generate');
    Route::get('runs/{id}', 'show')->where('id', $id);
    Route::get('runs/{id}/payslip', 'payslip')->where('id', $id);
    Route::post('runs/{id}/{action}', 'transition')->where([
        'id' => $id, 'action' => 'submit|return|refresh|finalize|record-payment',
    ]);
    Route::get('report', 'report');
});
