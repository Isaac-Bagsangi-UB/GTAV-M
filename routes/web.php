<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ChapterController;
use App\Http\Controllers\Admin\MatrixController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Attendee\DashboardController as AttendeeDashboardController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\EventBrowseController;
use App\Http\Controllers\Gate\ScannerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Manage\DashboardController;
use App\Http\Controllers\Manage\EventController as ManageEventController;
use App\Http\Controllers\Manage\EventLifecycleController;
use App\Http\Controllers\Manage\EventSpeakerController;
use App\Http\Controllers\Manage\EventStaffController;
use App\Http\Controllers\Manage\PaymentController;
use App\Http\Controllers\Manage\ReportController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Speaker\SessionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public
|--------------------------------------------------------------------------
*/
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/events', [EventBrowseController::class, 'index'])->name('events.index');
Route::get('/events/{event}', [EventBrowseController::class, 'show'])->name('events.show');
Route::get('/events/{event}/cover', [EventBrowseController::class, 'cover'])->name('events.cover');
Route::view('/contact', 'pages.contact')->name('contact');
Route::view('/privacy', 'pages.privacy')->name('privacy');
Route::view('/terms', 'pages.terms')->name('terms');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register');

    // Forgotten password: emailed single-use link
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:password-reset')->name('password.update');
});

/*
|--------------------------------------------------------------------------
| Signed-in users. The "role" middleware decides who may enter each area.
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', [HomeController::class, 'dashboard'])->name('dashboard');

    // Everyone's own profile: picture, details and password.
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::get('/profile/photo', [ProfileController::class, 'photo'])->name('profile.photo');
    Route::post('/profile/photo', [ProfileController::class, 'updatePhoto'])->name('profile.photo.update');
    Route::delete('/profile/photo', [ProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');

    // Everyone's own notifications: the full list, the polling feed used when the live connection drops, and read marks.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // Workshop materials. Access is checked per event (gates in AppServiceProvider).
    Route::get('/materials/{material}', [MaterialController::class, 'download'])->name('materials.download');
    Route::post('/events/{event}/materials', [MaterialController::class, 'store'])->name('materials.store');
    Route::delete('/materials/{material}', [MaterialController::class, 'destroy'])->name('materials.destroy');

    // Corporate Attendees
    Route::middleware('role:attendee')->group(function () {
        Route::get('/my/dashboard', [AttendeeDashboardController::class, 'index'])->name('attendee.dashboard');
        Route::get('/my/tickets', [AttendeeDashboardController::class, 'tickets'])->name('attendee.tickets');
        Route::get('/my/certificates', [AttendeeDashboardController::class, 'certificates'])->name('attendee.certificates');
        Route::get('/my/materials', [AttendeeDashboardController::class, 'materials'])->name('attendee.materials');
        Route::post('/events/{event}/register', [RegistrationController::class, 'store'])->name('registrations.store');
        Route::get('/my/registrations', [RegistrationController::class, 'index'])->name('registrations.index');
        Route::delete('/my/registrations/{registration}', [RegistrationController::class, 'destroy'])->name('registrations.destroy');
        Route::get('/my/registrations/{registration}/pass', [RegistrationController::class, 'pass'])->name('registrations.pass');
        Route::get('/my/registrations/{registration}/certificate', [RegistrationController::class, 'certificate'])->name('registrations.certificate');
        Route::get('/my/registrations/{registration}/status', [RegistrationController::class, 'status'])->name('registrations.status');
        Route::post('/my/registrations/{registration}/refund', [RegistrationController::class, 'requestRefund'])->middleware('throttle:10,1')->name('registrations.refund');
    });

    // Guest Speakers
    Route::middleware('role:speaker')->group(function () {
        Route::get('/speaker/sessions', [SessionController::class, 'index'])->name('speaker.sessions');
        Route::get('/speaker/sessions/{event}/certificate', [SessionController::class, 'certificate'])->name('speaker.certificate');
    });

    // Venue Gate Staff only, as defined in the user characteristics.
    Route::middleware('role:gate_staff')->group(function () {
        Route::get('/gate', [ScannerController::class, 'index'])->name('gate.scanner');
        Route::get('/gate/events', [ScannerController::class, 'events'])->name('gate.events');
        Route::get('/gate/attendance', [ScannerController::class, 'attendance'])->middleware('throttle:gate')->name('gate.attendance');
        Route::get('/gate/search', [ScannerController::class, 'search'])->middleware('throttle:gate')->name('gate.search');
        Route::post('/gate/scan', [ScannerController::class, 'scan'])->middleware('throttle:gate')->name('gate.scan');
    });

    // Regional Chapter Managers and Global Event Administrators
    Route::middleware('role:admin,chapter_manager')->prefix('manage')->name('manage.')->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/events/{event}/export', [ManageEventController::class, 'export'])->name('events.export');
        Route::post('/events/{event}/speakers', [EventSpeakerController::class, 'store'])->name('events.speakers.store');
        Route::delete('/events/{event}/speakers/{user}', [EventSpeakerController::class, 'destroy'])->name('events.speakers.destroy');
        Route::post('/events/{event}/staff', [EventStaffController::class, 'store'])->name('events.staff.store');
        Route::delete('/events/{event}/staff/{user}', [EventStaffController::class, 'destroy'])->name('events.staff.destroy');
        Route::post('/events/{event}/lifecycle/{action}', EventLifecycleController::class)
            ->whereIn('action', ['publish', 'unpublish', 'close_registration', 'reopen_registration', 'cancel', 'archive'])
            ->name('events.lifecycle');
        Route::resource('events', ManageEventController::class);

        // Payments: verification (chapter managers and administrators) and refunds (administrators).
        Route::get('/payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::post('/payments/{registration}/verify', [PaymentController::class, 'verify'])->name('payments.verify');
        Route::post('/payments/{registration}/reject', [PaymentController::class, 'reject'])->name('payments.reject');
        Route::post('/payments/{registration}/refund', [PaymentController::class, 'refund'])->name('payments.refund');

        // Reports (PDF)
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/chapter-performance', [ReportController::class, 'chapterPerformance'])->name('reports.chapter-performance');
        Route::get('/reports/event-attendance', [ReportController::class, 'eventAttendance'])->name('reports.event-attendance');
        Route::get('/reports/registration-revenue', [ReportController::class, 'registrationRevenue'])->name('reports.registration-revenue');
    });

    // Global Event Administrators only
    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::post('/chapters/{chapter}/status/{action}', [ChapterController::class, 'transition'])
            ->whereIn('action', ['deactivate', 'reactivate', 'archive', 'restore'])
            ->name('chapters.transition');
        Route::post('/chapters/{chapter}/managers', [ChapterController::class, 'storeManager'])->name('chapters.managers.store');
        Route::resource('chapters', ChapterController::class);
        Route::resource('users', UserController::class)->except(['show', 'destroy']);
        Route::patch('/users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
        Route::patch('/users/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate');
        Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])->name('users.password-reset');
        Route::get('/matrix', [MatrixController::class, 'index'])->name('matrix');
        Route::get('/audit-log', [AuditLogController::class, 'index'])->name('audit-log');
        Route::get('/audit-log/export', [AuditLogController::class, 'export'])->name('audit-log.export');
        Route::get('/audit-log/{auditLog}', [AuditLogController::class, 'show'])->whereNumber('auditLog')->name('audit-log.show');
    });
});
