<?php

use App\Http\Controllers\Api\V1\AttendanceRegistersController;
use Illuminate\Support\Facades\Route;

$idPattern = '[1-9][0-9]{0,17}';
Route::prefix('attendance')->controller(AttendanceRegistersController::class)->group(function () use ($idPattern): void {
    Route::get('/register', 'register');
    Route::get('/sessions', 'sessions');
    Route::post('/sessions', 'create');
    Route::get('/sessions/{id}', 'session')->where('id', $idPattern);
    Route::patch('/sessions/{id}', 'mark')->where('id', $idPattern);
    Route::post('/sessions/{id}/refresh', 'refresh')->where('id', $idPattern);
    Route::post('/sessions/{id}/submit', 'submit')->where('id', $idPattern);
    Route::post('/sessions/{id}/lock', 'lock')->where('id', $idPattern);
});
