<?php

use App\Http\Controllers\Api\V1\HrController;
use App\Http\Middleware\PrivateAttendanceResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('hr')->controller(HrController::class)->middleware(PrivateAttendanceResponse::class)->group(function (): void {
    $catalog = 'departments|designations|leave-types';
    $positive = '[1-9][0-9]{0,17}';
    Route::get('/{catalog}', 'catalog')->where('catalog', $catalog);
    Route::post('/{catalog}', 'createCatalog')->where('catalog', $catalog);
    Route::patch('/{catalog}/{id}', 'updateCatalog')->where(['catalog' => $catalog, 'id' => $positive]);
    Route::get('/staff', 'staff');
    Route::post('/staff', 'createStaff');
    Route::patch('/staff/{id}', 'updateStaff')->where('id', $positive);
    Route::get('/attendance', 'attendance');
    Route::post('/attendance', 'createAttendance');
    Route::patch('/attendance/{id}', 'correctAttendance')->where('id', $positive);
    Route::get('/leave-requests', 'leave');
    Route::post('/leave-requests', 'requestLeave');
    Route::post('/leave-requests/{id}/review', 'reviewLeave')->where('id', $positive);
});
