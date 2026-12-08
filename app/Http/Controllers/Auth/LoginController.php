<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Notifications\SecurityAlert;
use App\Support\Recipients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            AuditLog::record('auth.login_failed', 'Failed sign-in attempt for '.$credentials['email'], status: AuditLog::FAILED);

            return back()
                ->withErrors(['email' => 'These credentials do not match our records.'])
                ->onlyInput('email');
        }

        if (! $request->user()->isActive()) {
            AuditLog::record('auth.login_blocked', 'Sign-in refused for deactivated account '.$credentials['email'], $request->user(), AuditLog::DENIED);
            // Administrators hear about it once an hour per account at most, so repeated attempts do not flood them.
            if (Cache::add('security-alert:blocked:'.$request->user()->id, true, now()->addHour())) {
                Notification::send(Recipients::administrators(), new SecurityAlert(
                    'Deactivated account tried to sign in',
                    $request->user()->name.' ('.$request->user()->email.') tried to sign in, and was refused because the account is deactivated.',
                    route('admin.audit-log', ['q' => $request->user()->email]),
                    'Open audit log',
                ));
            }
            Auth::logout();

            return back()
                ->withErrors(['email' => 'This account has been deactivated. Contact an administrator if you think this is a mistake.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();
        AuditLog::record('auth.login', $request->user()->email.' logged in');

        return redirect()->intended(route($request->user()->homeRoute()));
    }

    public function destroy(Request $request): RedirectResponse
    {
        AuditLog::record('auth.logout', $request->user()->email.' logged out');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
