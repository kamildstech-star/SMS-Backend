<?php

use App\Domain\Academics\AcademicResource;
use App\Http\Controllers\Api\V1\AcademicsController;
use App\Http\Controllers\Api\V1\AttendanceOptionsController;
use App\Http\Controllers\Api\V1\FeeOptionsController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\RolesController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\StripeSandboxController;
use App\Http\Controllers\Api\V1\UsersController;
use App\Http\Middleware\PrivateAttendanceResponse;
use App\Http\Middleware\PrivateFinanceResponse;
use App\Http\Middleware\PrivateOperationsResponse;
use App\Http\Middleware\RequireActiveSession;
use Illuminate\Support\Facades\Route;

// The Stripe sender does not have a school login; its raw request is signature-verified.
Route::post('/v1/stripe-sandbox/webhook', [StripeSandboxController::class, 'webhook'])->middleware('throttle:180,1');

// Sanctum's statefulApi middleware initializes the cookie session. Phase 1 accepts only the web session guard.
Route::prefix('v1')->middleware(['auth:web', RequireActiveSession::class, 'throttle:sms-api'])->group(function () {
    Route::get('/me', [ProfileController::class, 'show']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::get('/users', [UsersController::class, 'index']);
    Route::post('/users', [UsersController::class, 'store']);
    Route::get('/users/{id}', [UsersController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
    Route::patch('/users/{id}', [UsersController::class, 'update'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/roles', [RolesController::class, 'index']);
    Route::post('/roles', [RolesController::class, 'store']);
    Route::get('/roles/{id}', [RolesController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
    Route::patch('/roles/{id}', [RolesController::class, 'update'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/permissions', [RolesController::class, 'permissions']);
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::patch('/settings', [SettingsController::class, 'update']);
    require __DIR__.'/phase-three-core.php';
    require __DIR__.'/phase-three-io.php';
    Route::middleware(PrivateFinanceResponse::class)->group(function (): void {
        Route::get('/fees/options', FeeOptionsController::class);
        require __DIR__.'/phase-four-reports.php';
        require __DIR__.'/phase-four-billing.php';
        require __DIR__.'/phase-four-collections.php';
    });

    Route::middleware(PrivateAttendanceResponse::class)->group(function (): void {
        Route::get('/attendance/options', AttendanceOptionsController::class);
        require __DIR__.'/phase-five-registers.php';
        require __DIR__.'/phase-five-workflows.php';
        require __DIR__.'/phase-five-reports.php';
    });

    require __DIR__.'/phase-six-exams.php';
    require __DIR__.'/phase-six-promotions.php';
    require __DIR__.'/phase-seven-teaching.php';
    require __DIR__.'/phase-eight-identity.php';
    require __DIR__.'/phase-eight-engagement.php';
    require __DIR__.'/phase-eight-notifications.php';

    Route::middleware(PrivateFinanceResponse::class)->group(function (): void {
        require __DIR__.'/phase-nine-hr.php';
        require __DIR__.'/phase-nine-payroll.php';
        require __DIR__.'/phase-nine-leave-policy.php';
        require __DIR__.'/phase-nine-payroll-ledger.php';
    });

    Route::middleware(PrivateOperationsResponse::class)->group(function (): void {
        require __DIR__.'/phase-ten-library.php';
        require __DIR__.'/phase-ten-transport.php';
        require __DIR__.'/phase-ten-inventory.php';
        require __DIR__.'/phase-ten-operations.php';
        require __DIR__.'/phase-eleven-stripe-sandbox.php';
    });

    Route::prefix('academics')->group(function () {
        $resource = implode('|', array_column(AcademicResource::cases(), 'value'));
        $id = '[1-9][0-9]{0,17}';
        Route::get('/', [AcademicsController::class, 'summary']);
        Route::get('/staff-account-options', [AcademicsController::class, 'accountOptions']);
        Route::post('/years/{id}/activate', [AcademicsController::class, 'activate'])->where('id', $id);
        Route::post('/years/{id}/close', [AcademicsController::class, 'close'])->where('id', $id);
        Route::get('/{resource}', [AcademicsController::class, 'index'])->where('resource', $resource);
        Route::post('/{resource}', [AcademicsController::class, 'store'])->where('resource', $resource);
        Route::get('/{resource}/{id}', [AcademicsController::class, 'show'])->where(['resource' => $resource, 'id' => $id]);
        Route::patch('/{resource}/{id}', [AcademicsController::class, 'update'])->where(['resource' => $resource, 'id' => $id]);
    });

    // Preserve the endpoint names proposed in the technical handoff as exact aliases.
    foreach ([
        'academic-years' => AcademicResource::Years,
        'classes' => AcademicResource::Classes,
        'sections' => AcademicResource::Sections,
        'subjects' => AcademicResource::Subjects,
        'teacher-assignments' => AcademicResource::Assignments,
        'academic-calendar' => AcademicResource::Holidays,
    ] as $path => $resource) {
        $id = '[1-9][0-9]{0,17}';
        Route::get("/{$path}", [AcademicsController::class, 'index'])->defaults('resource', $resource->value);
        Route::post("/{$path}", [AcademicsController::class, 'store'])->defaults('resource', $resource->value);
        Route::get("/{$path}/{id}", [AcademicsController::class, 'show'])->where('id', $id)->defaults('resource', $resource->value);
        Route::patch("/{$path}/{id}", [AcademicsController::class, 'update'])->where('id', $id)->defaults('resource', $resource->value);
    }
    Route::post('/academic-years/{id}/activate', [AcademicsController::class, 'activate'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/academic-years/{id}/close', [AcademicsController::class, 'close'])->where('id', '[1-9][0-9]{0,17}');
});
