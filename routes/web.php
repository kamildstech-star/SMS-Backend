<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['name' => config('app.name'), 'api' => '/api/v1']));
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:sms-login')->name('login');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::post('/forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:sms-recovery')->name('password.email');
Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:sms-recovery')->name('password.reset');
