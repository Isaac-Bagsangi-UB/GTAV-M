<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CheckInController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\ReportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API v1  (all URLs are prefixed with /api)
|--------------------------------------------------------------------------
| Authentication: Laravel Sanctum bearer tokens.
|   1. POST /api/v1/auth/token  { email, password, device_name }
|   2. Send "Authorization: Bearer <token>" with every other request.
| Response shapes: app/Http/Resources. Tests: tests/Feature/ApiEndpointsTest.php.
*/
Route::prefix('v1')->group(function () {
    // Public
    Route::post('auth/token', [AuthController::class, 'token'])->middleware('throttle:api-token');
    Route::get('events', [EventController::class, 'index']);
    Route::get('events/{event}', [EventController::class, 'show']);

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        // Open before the email is confirmed, so an app can tell the person what is missing.
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        // Everything else needs a confirmed email address, checked before the role: an unconfirmed account gets
        // 403 "Your email address is not verified.", the same rule as the website.
        Route::middleware('verified')->group(function () {
            // Corporate Attendees
            Route::middleware('role:attendee')->group(function () {
                Route::get('registrations', [RegistrationController::class, 'index']);
                Route::post('events/{event}/registrations', [RegistrationController::class, 'store']);
                Route::delete('registrations/{registration}', [RegistrationController::class, 'destroy']);
            });

            // Only gate staff may scan passes or manually search ticket holders.
            Route::middleware('role:gate_staff')->group(function () {
                Route::post('checkins/scan', [CheckInController::class, 'scan'])->middleware('throttle:gate');
                Route::get('events/{event}/attendees', [CheckInController::class, 'attendees'])->middleware('throttle:gate');
            });

            // Gate staff and chapter managers can view their chapter's live attendance; admins can view all.
            Route::middleware('role:gate_staff,chapter_manager,admin')
                ->get('events/{event}/attendance', [CheckInController::class, 'attendance']);

            // Managers and administrators
            Route::middleware('role:admin,chapter_manager')->group(function () {
                Route::get('reports/chapters', [ReportController::class, 'chapters']);
                Route::get('reports/chapters/{chapter}', [ReportController::class, 'chapter']);
            });
        });
    });
});
