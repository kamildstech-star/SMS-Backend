<?php

use App\Http\Controllers\Api\V1\PortalIdentityController;
use App\Http\Controllers\Api\V1\PortalReadController;
use Illuminate\Support\Facades\Route;

$portalId = '[1-9][0-9]{0,17}';

Route::prefix('/portal-identities')->controller(PortalIdentityController::class)->group(function () use ($portalId): void {
    Route::get('/', 'index');
    Route::get('/options', 'options');
    Route::post('/', 'verify');
    Route::delete('/{id}', 'revoke')->where('id', $portalId);
});

Route::prefix('/portal/children')->controller(PortalReadController::class)->group(function () use ($portalId): void {
    Route::get('/', 'children');
    Route::get('/{student}', 'dashboard')->where('student', $portalId);
    Route::get('/{student}/attendance', 'attendance')->where('student', $portalId);
    Route::get('/{student}/invoices/{id}/pdf', 'invoice')->where(['student' => $portalId, 'id' => $portalId]);
    Route::get('/{student}/receipts/{id}/pdf', 'receipt')->where(['student' => $portalId, 'id' => $portalId]);
    Route::get('/{student}/report-cards/{exam}', 'reportCard')->where(['student' => $portalId, 'exam' => $portalId]);
});
