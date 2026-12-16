<?php

use App\Http\Controllers\Api\V1\PromotionController;
use App\Http\Middleware\PrivateAttendanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('promotions')->middleware(PrivateAttendanceResponse::class)->controller(PromotionController::class)->group(function (): void {
    Route::get('/options', 'options');
    Route::get('/candidates', 'candidates');
    Route::post('/preview', 'preview');
    Route::post('/', 'store');
    Route::get('/', 'index');
    Route::get('/{id}', 'show')->whereNumber('id');
});
