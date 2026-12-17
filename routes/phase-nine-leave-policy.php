<?php

use App\Http\Controllers\Api\V1\HrLeavePolicyController;
use App\Http\Middleware\PrivateAttendanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('hr')->controller(HrLeavePolicyController::class)->middleware(PrivateAttendanceResponse::class)->group(function (): void {
    Route::get('/leave-policies', 'policies');
    Route::post('/leave-policies', 'createPolicy');
    Route::get('/leave-grants', 'grants');
    Route::post('/leave-grants', 'setGrant');
});
