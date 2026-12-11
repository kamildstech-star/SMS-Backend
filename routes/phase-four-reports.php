<?php

use App\Http\Controllers\Api\V1\FeeReportsController;
use Illuminate\Support\Facades\Route;

$idPattern = '[1-9][0-9]{0,17}';
Route::get('/fees/dashboard', [FeeReportsController::class, 'dashboard']);
Route::get('/fees/defaulters', [FeeReportsController::class, 'defaulters']);
Route::get('/fees/ledger', [FeeReportsController::class, 'ledger']);
Route::get('/fees/collections', [FeeReportsController::class, 'collections']);
Route::get('/fee-invoices/{id}/challan', [FeeReportsController::class, 'challan'])->where('id', $idPattern);
Route::get('/fee-payments/{id}/receipt', [FeeReportsController::class, 'receipt'])->where('id', $idPattern);
Route::get('/fee-invoices/{id}/pdf', [FeeReportsController::class, 'invoicePdf'])->where('id', $idPattern);
Route::get('/fee-invoices/{id}/challan/pdf', [FeeReportsController::class, 'challanPdf'])->where('id', $idPattern);
Route::get('/fee-payments/{id}/receipt/pdf', [FeeReportsController::class, 'receiptPdf'])->where('id', $idPattern);
