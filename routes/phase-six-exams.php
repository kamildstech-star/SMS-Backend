<?php

use App\Http\Controllers\Api\V1\ExamsController;
use Illuminate\Support\Facades\Route;

$examId = '[1-9][0-9]{0,17}';
Route::controller(ExamsController::class)->prefix('exams')->group(function () use ($examId): void {
    Route::get('/', 'index');
    Route::post('/', 'create');
    Route::get('/options', 'options');
    Route::get('/types', 'types');
    Route::post('/types', 'createType');
    Route::patch('/types/{id}', 'updateType')->where('id', $examId);
    Route::get('/{id}', 'detail')->where('id', $examId);
    Route::post('/{id}/subjects', 'addSubject')->where('id', $examId);
    Route::patch('/{id}/subjects/{subject}', 'editSubject')->where(['id' => $examId, 'subject' => $examId]);
    Route::delete('/{id}/subjects/{subject}', 'removeSubject')->where(['id' => $examId, 'subject' => $examId]);
    Route::put('/{id}/marks', 'marks')->where('id', $examId);
    Route::post('/{id}/{action}', 'transition')->where(['id' => $examId, 'action' => 'submit|approve|publish|reopen|revise|refresh-roster']);
    Route::get('/{id}/results', 'results')->where('id', $examId);
    Route::get('/{id}/report-cards/{student}', 'reportCard')->where(['id' => $examId, 'student' => $examId]);
});
Route::get('/students/{student}/results', [ExamsController::class, 'student'])->where('student', $examId);
