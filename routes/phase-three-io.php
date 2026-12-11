<?php

use App\Domain\StudentIntake\DocumentOwner;
use App\Http\Controllers\Api\V1\PhaseThreeDocumentsController;
use App\Http\Controllers\Api\V1\PhaseThreeStudentImportController;
use Illuminate\Support\Facades\Route;

Route::post('/students/import', PhaseThreeStudentImportController::class);

foreach (DocumentOwner::cases() as $owner) {
    $documents = '/'.$owner->value.'/{id}/documents';
    $id = '[1-9][0-9]{0,17}';
    Route::get($documents, [PhaseThreeDocumentsController::class, 'index'])
        ->where('id', $id)->defaults('document_owner', $owner->value);
    Route::post($documents, [PhaseThreeDocumentsController::class, 'store'])
        ->where('id', $id)->defaults('document_owner', $owner->value);
    Route::get($documents.'/{docId}/download', [PhaseThreeDocumentsController::class, 'download'])
        ->where(['id' => $id, 'docId' => $id])->defaults('document_owner', $owner->value);
}
