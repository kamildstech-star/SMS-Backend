<?php

use App\Http\Controllers\Api\V1\FeeBillingController;
use Illuminate\Support\Facades\Route;

$idPattern = '[1-9][0-9]{0,17}';
Route::controller(FeeBillingController::class)->group(function () use ($idPattern): void {
    Route::get('/fee-heads', 'heads');
    Route::post('/fee-heads', 'createHead');
    Route::patch('/fee-heads/{id}', 'updateHead')->where('id', $idPattern);
    Route::get('/fee-structures', 'structures');
    Route::post('/fee-structures', 'createStructure');
    Route::get('/fee-structures/{id}', 'structure')->where('id', $idPattern);
    Route::get('/fee-assignments', 'assignments');
    Route::post('/fee-assignments', 'createAssignment');
    Route::get('/fee-concessions', 'concessions');
    Route::post('/fee-concessions', 'createConcession');
    Route::get('/fee-invoices', 'invoices');
    Route::get('/fee-invoices/{id}', 'invoice')->where('id', $idPattern);
    Route::post('/fee-invoices/generate', 'generate');
    Route::post('/fee-invoices/{id}/late-fee', 'lateFee')->where('id', $idPattern);
});
