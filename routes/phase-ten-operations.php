<?php

use App\Http\Controllers\Api\V1\SchoolOperationsController;
use Illuminate\Support\Facades\Route;

Route::prefix('operations')->controller(SchoolOperationsController::class)->group(function (): void {
    Route::get('/expense-categories', 'categories');
    Route::post('/expense-categories', 'createCategory');
    Route::patch('/expense-categories/{id}', 'updateCategory')->whereNumber('id');
    Route::get('/expenses', 'expenses');
    Route::get('/expense-vendors', 'expenseVendors');
    Route::get('/expense-report', 'report');
    Route::post('/expenses', 'submitExpense');
    Route::post('/expenses/{id}/reverse', 'submitReversal')->whereNumber('id');
    Route::post('/expenses/{id}/decision', 'decideExpense')->whereNumber('id');
    Route::get('/events', 'events');
    Route::post('/events', 'createEvent');
    Route::patch('/events/{id}', 'updateEvent')->whereNumber('id');
    Route::post('/events/{id}/cancel', 'cancelEvent')->whereNumber('id');
    Route::get('/discipline', 'cases');
    Route::get('/discipline/pupils', 'pupils');
    Route::post('/discipline', 'createCase');
    Route::get('/discipline/{id}', 'disciplineDetail')->whereNumber('id');
    Route::post('/discipline/{id}/status', 'transitionCase')->whereNumber('id');
});
