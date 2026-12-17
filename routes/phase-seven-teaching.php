<?php

use App\Http\Controllers\Api\V1\TeachingController;
use Illuminate\Support\Facades\Route;

$teachingId = '[1-9][0-9]{0,17}';

Route::controller(TeachingController::class)->group(function () use ($teachingId): void {
    Route::get('/teacher-workspace', 'workspace');
    Route::prefix('timetable')->group(function () use ($teachingId): void {
        Route::get('/options', 'options');
        Route::get('/', 'timetable');
        Route::post('/rooms', 'createRoom');
        Route::patch('/rooms/{id}', 'updateRoom')->where('id', $teachingId);
        Route::post('/periods', 'createPeriod');
        Route::patch('/periods/{id}', 'updatePeriod')->where('id', $teachingId);
        Route::post('/', 'createSlot');
        Route::patch('/{id}', 'updateSlot')->where('id', $teachingId);
        Route::delete('/{id}', 'deleteSlot')->where('id', $teachingId);
        Route::match(['put', 'delete'], '/{id}/substitution', 'substitute')->where('id', $teachingId);
    });
    Route::prefix('homework')->group(function () use ($teachingId): void {
        Route::get('/', 'homework');
        Route::post('/', 'createHomework');
        Route::get('/{id}', 'showHomework')->where('id', $teachingId);
        Route::patch('/{id}', 'updateHomework')->where('id', $teachingId);
        Route::post('/{id}/publish', 'publish')->where('id', $teachingId);
        Route::post('/{id}/close', 'close')->where('id', $teachingId);
        Route::post('/{id}/attachments', 'upload')->where('id', $teachingId);
        Route::get('/{id}/attachments/{attachment}', 'download')->where(['id' => $teachingId, 'attachment' => $teachingId]);
        Route::delete('/{id}/attachments/{attachment}', 'deleteAttachment')->where(['id' => $teachingId, 'attachment' => $teachingId]);
        Route::get('/{id}/submissions', 'submissions')->where('id', $teachingId);
        Route::put('/{id}/submissions/{student}', 'receive')->where(['id' => $teachingId, 'student' => $teachingId]);
    });
});
