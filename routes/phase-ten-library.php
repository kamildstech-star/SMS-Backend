<?php

use App\Http\Controllers\Api\V1\LibraryController;
use Illuminate\Support\Facades\Route;

Route::prefix('library')->controller(LibraryController::class)->group(function (): void {
    $id = '[1-9][0-9]{0,17}';
    Route::get('/{kind}', 'list')->whereIn('kind', ['books', 'copies', 'loans', 'borrowers', 'policy']);
    Route::post('/books', 'createBook');
    Route::patch('/books/{id}', 'updateBook')->where('id', $id);
    Route::post('/copies', 'createCopy');
    Route::patch('/copies/{id}', 'updateCopy')->where('id', $id);
    Route::put('/policy', 'savePolicy');
    Route::post('/loans', 'issue');
    Route::post('/loans/{id}/return', 'finish')->where('id', $id);
    Route::post('/loans/{id}/incident', 'incident')->where('id', $id);
    Route::post('/copies/{id}/restore', 'restoreCopy')->where('id', $id);
});
