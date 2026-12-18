<?php

use App\Http\Controllers\Api\V1\LibraryController;
use Illuminate\Support\Facades\Route;

Route::prefix('library')->controller(LibraryController::class)->group(function (): void {
    Route::get('/{kind}', 'list')->whereIn('kind', ['books', 'copies', 'loans', 'borrowers', 'policy']);
    Route::post('/books', 'createBook');
    Route::patch('/books/{id}', 'updateBook')->whereNumber('id');
    Route::post('/copies', 'createCopy');
    Route::patch('/copies/{id}', 'updateCopy')->whereNumber('id');
    Route::put('/policy', 'savePolicy');
    Route::post('/loans', 'issue');
    Route::post('/loans/{id}/return', 'finish')->whereNumber('id');
});
