<?php

use App\Http\Controllers\Api\V1\AttendanceWorkflowController;
use Illuminate\Support\Facades\Route;

$id = '[1-9][0-9]{0,17}';
Route::controller(AttendanceWorkflowController::class)->prefix('attendance')->group(function () use ($id): void {
    Route::get('/leave-requests', 'leaveRequests');
    Route::post('/leave-requests', 'requestLeave');
    Route::post('/leave-requests/{id}/{action}', 'reviewLeave')->where(['id' => $id, 'action' => 'approve|reject']);
    Route::get('/amendments', 'amendments');
    Route::post('/records/{id}/amend', 'requestAmendment')->where('id', $id);
    Route::post('/amendments/{id}/{action}', 'reviewAmendment')->where(['id' => $id, 'action' => 'approve|reject']);
});
