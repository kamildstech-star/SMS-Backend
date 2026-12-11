<?php

use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\RolesController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\UsersController;
use App\Http\Middleware\RequireActiveSession;
use Illuminate\Support\Facades\Route;

// Sanctum's statefulApi middleware initializes the cookie session. Phase 1 accepts only the web session guard.
Route::prefix('v1')->middleware(['auth:web', RequireActiveSession::class, 'throttle:sms-api'])->group(function () {
    Route::get('/me', [ProfileController::class, 'show']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::get('/users', [UsersController::class, 'index']);
    Route::post('/users', [UsersController::class, 'store']);
    Route::get('/users/{id}', [UsersController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
    Route::patch('/users/{id}', [UsersController::class, 'update'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/roles', [RolesController::class, 'index']);
    Route::post('/roles', [RolesController::class, 'store']);
    Route::get('/roles/{id}', [RolesController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
    Route::patch('/roles/{id}', [RolesController::class, 'update'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/permissions', [RolesController::class, 'permissions']);
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::patch('/settings', [SettingsController::class, 'update']);
});
