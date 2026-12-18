<?php

use App\Http\Controllers\Api\V1\StripeSandboxController;
use Illuminate\Support\Facades\Route;

$id = '[1-9][0-9]{0,17}';
Route::controller(StripeSandboxController::class)->group(function () use ($id): void {
    Route::get('/portal/children/{student}/stripe-payments', 'history')->where('student', $id);
    Route::post('/portal/children/{student}/stripe-payments/{invoice}', 'start')
        ->where(['student' => $id, 'invoice' => $id])->middleware('throttle:12,1');
    Route::get('/stripe-sandbox/reconciliation', 'reconciliation');
});
