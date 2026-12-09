<?php

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\PreventSensitiveCaching;
use App\Http\Middleware\SecurityHeaders;
use App\Models\AuditLog;
use App\Support\SignOut;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => EnsureRole::class,
            'active' => EnsureAccountIsActive::class,
        ]);

        // A deactivated account is signed out on its next page view.
        $middleware->web(append: [EnsureAccountIsActive::class, PreventSensitiveCaching::class]);
        $middleware->api(append: [PreventSensitiveCaching::class]);

        // A signed-out visitor sent to the login page from a protected page is told why: they logged out, or their
        // session expired. A first-time visitor just sees the login form.
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->hasSession() && ($reason = SignOut::reasonFor($request))) {
                $request->session()->flash('error', $reason);
            }

            return route('login');
        });

        // A signed-in person who opens a guest-only page (log in, create account, forgotten password) is taken to their
        // own role's home instead; the form is never shown while a session is open.
        $middleware->redirectUsersTo(fn (Request $request) => route($request->user()->homeRoute()));

        // Security headers on every web and API response.
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Every refused request (wrong role, another chapter's record, a deactivated account) goes into the audit log.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() === 403) {
                AuditLog::record(
                    'access.denied',
                    'Refused '.$request->method().' /'.ltrim($request->path(), '/').($e->getMessage() !== '' ? ': '.$e->getMessage() : ''),
                    status: AuditLog::DENIED,
                );
            }

            return null;
        });

        // A form sent after the session ended (its CSRF token is no longer valid): explain instead of a bare 419 page.
        // Laravel has already turned the TokenMismatchException into a 419 HTTP exception by the time this runs.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $e->getPrevious() instanceof TokenMismatchException) {
                return null;
            }
            if ($request->is('api/*') || $request->expectsJson() || $request->ajax()) {
                return null;
            }
            if ($request->user() === null) {
                return redirect()->route('login')->with('error', 'Your session has expired. Please log in again.');
            }

            return back()->withInput($request->except(['password', 'password_confirmation', '_token']))
                ->with('error', 'This page was open for too long, so the form was not sent. Please try again.');
        });

        // The REST API always answers in JSON, even when the client forgets the Accept header, and so does every
        // background request from the pages (fetch with X-Requested-With), so an expired session there is a 401,
        // never a login page loaded into a dialog.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson() || $request->ajax()
        );
    })->create();
