<?php

use App\Http\Controllers\Api\V1\PortalEngagementController;
use Illuminate\Support\Facades\Route;

Route::controller(PortalEngagementController::class)->group(function (): void {
    $number = '[1-9][0-9]{0,17}';
    Route::prefix('portal/children/{student}')->where(['student' => $number, 'id' => $number, 'attachment' => $number])->group(function (): void {
        Route::get('/homework', 'homework');
        Route::get('/homework/{id}/attachments/{attachment}', 'downloadHomework');
        Route::post('/homework/{id}/submission', 'submission');
        Route::get('/homework/{id}/submission', 'downloadOwnSubmission');
        Route::get('/care', 'care');
        Route::post('/care', 'requestCare');
    });
    Route::prefix('homework/{id}/portal-submissions')->where(['id' => $number, 'student' => $number])->group(function (): void {
        Route::get('/', 'portalSubmissions');
        Route::put('/{student}', 'reviewSubmission');
        Route::get('/{student}/file', 'downloadSubmission');
    });
    Route::get('/portal/announcements', 'announcements');
    Route::prefix('portal-office')->group(function () use ($number): void {
        Route::get('/care', 'officeCare');
        Route::patch('/care/{id}', 'reviewCare')->where('id', $number);
        Route::get('/announcement-options', 'announcementOptions');
        Route::get('/announcements', 'officeAnnouncements');
        Route::post('/announcements', 'publishAnnouncement');
    });
});
