<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Support\Recipients;
use App\Support\SafeRedirect;
use App\Support\SignOut;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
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
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);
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
            $blocked = $request->user();
            $state = strtolower($blocked->statusLabel());
            AuditLog::record('auth.login_blocked', 'Sign-in refused for '.$state.' account '.$credentials['email'], $blocked, AuditLog::DENIED);
            // Administrators hear about it once an hour per account at most, so repeated attempts do not flood them.
            if ($blocked->accountStatus() !== User::STATUS_PENDING && Cache::add('security-alert:blocked:'.$blocked->id, true, now()->addHour())) {
                Notification::send(Recipients::administrators(), new SecurityAlert(
                    ucfirst($state).' account tried to sign in',
                    $blocked->name.' ('.$blocked->email.') tried to sign in, and was refused because the account is '.$state.'.',
                    route('admin.audit-log', ['q' => $request->user()->email]),
                    'Open audit log',
                ));
            }
            Auth::logout();
            Cookie::queue(Cookie::forget(SignOut::MARKER));

            return back()->withErrors(['email' => $blocked->blockedMessage()])->onlyInput('email');
        }

        $request->session()->regenerate();
        AuditLog::record('auth.login', $request->user()->email.' logged in');

        return redirect()->to(SafeRedirect::afterLogin($request, $request->user()));
    }

    public function destroy(Request $request): RedirectResponse
    {
        AuditLog::record('auth.logout', $request->user()->email.' logged out');
        SignOut::end($request);

        return redirect()->route('home')->with('status', 'You have logged out.');
    }
}
