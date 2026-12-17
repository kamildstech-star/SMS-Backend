<?php

use App\Http\Controllers\Api\V1\PortalNotificationsController;
use Illuminate\Support\Facades\Route;

Route::controller(PortalNotificationsController::class)->group(function (): void {
    Route::get('/portal/notification-preferences', 'preferences');
    Route::patch('/portal/notification-preferences', 'updatePreferences');
    Route::get('/portal/notifications', 'index');
    Route::post('/portal/notifications/{id}/read', 'read')->where('id', '[1-9][0-9]{0,17}');
    Route::get('/portal-office/notification-templates', 'templates');
    Route::patch('/portal-office/notification-templates/announcement.published', 'saveTemplate');
    Route::get('/portal-office/notification-events', 'events');
});
