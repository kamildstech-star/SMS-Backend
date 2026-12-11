<?php

use App\Http\Controllers\Api\V1\StudentLifecycleController;
use Illuminate\Support\Facades\Route;

$idPattern = '[1-9][0-9]{0,17}';
Route::controller(StudentLifecycleController::class)->group(function () use ($idPattern): void {
    Route::get('/admissions/summary', 'admissionsSummary');
    Route::get('/admissions/enquiries', 'enquiries');
    Route::post('/admissions/enquiries', 'createEnquiry');
    Route::get('/admissions/enquiries/{id}', 'enquiry')->where('id', $idPattern);
    Route::patch('/admissions/enquiries/{id}', 'updateEnquiry')->where('id', $idPattern);
    Route::get('/admissions', 'applications');
    Route::post('/admissions', 'createApplication');
    Route::get('/admissions/{id}', 'application')->where('id', $idPattern);
    Route::patch('/admissions/{id}', 'updateApplication')->where('id', $idPattern);
    Route::post('/admissions/{id}/{action}', 'applicationTransition')
        ->where(['id' => $idPattern, 'action' => 'submit|review|approve|reject']);

    Route::get('/students/options', 'options');
    Route::get('/students', 'students');
    Route::post('/students', 'createStudent');
    Route::get('/students/{id}', 'student')->where('id', $idPattern);
    Route::patch('/students/{id}', 'updateStudent')->where('id', $idPattern);
    Route::post('/students/{id}/enrollments', 'enrollment')->where('id', $idPattern);
    Route::post('/students/{id}/transfers', 'transfer')->where('id', $idPattern);
    Route::post('/students/{id}/{action}', 'exit')->where(['id' => $idPattern, 'action' => 'withdraw|graduate']);

    Route::get('/guardians', 'guardians');
    Route::post('/guardians', 'createGuardian');
    Route::get('/guardians/{id}', 'guardian')->where('id', $idPattern);
    Route::patch('/guardians/{id}', 'updateGuardian')->where('id', $idPattern);
    Route::get('/students/{id}/guardians', 'studentGuardians')->where('id', $idPattern);
    Route::post('/students/{id}/guardians', 'linkGuardian')->where('id', $idPattern);
    Route::patch('/students/{id}/guardians/{linkId}', 'updateGuardianLink')->where(['id' => $idPattern, 'linkId' => $idPattern]);
    Route::post('/students/{id}/guardians/{linkId}/{action}', 'verifyGuardianLink')
        ->where(['id' => $idPattern, 'linkId' => $idPattern, 'action' => 'verify|revoke']);
});
