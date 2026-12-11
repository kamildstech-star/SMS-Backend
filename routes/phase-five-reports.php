<?php

use App\Http\Controllers\Api\V1\AttendanceReportsController;
use Illuminate\Support\Facades\Route;

Route::get('/reports/attendance', [AttendanceReportsController::class, 'index']);
Route::get('/students/{id}/attendance', [AttendanceReportsController::class, 'student'])->where('id', '[1-9][0-9]{0,17}');
