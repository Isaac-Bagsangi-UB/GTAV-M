<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AccountInvitations;
use App\Support\SignOut;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Accepting an administrator's invitation: the emailed single-use link opens a page where the person chooses their
 * own password. Only then is the account created; it counts as verified, since the link reached the inbox.
 */
class AccountInvitationController extends Controller
{
    public function __construct(private AccountInvitations $invitations) {}

    public function show(Request $request, string $token): View
    {
        return view('auth.accept-invitation', [
            'token' => $token,
            'invitation' => $this->invitations->findUsable($token),
            'signedInAs' => $request->user(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->user() !== null) {
            return back()->withErrors(['token' => 'Log out first: this browser is signed in as '.$request->user()->email.'.']);
        }

        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $user = $this->invitations->accept($data['token'], $data['password']);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route($user->homeRoute())->with('success', 'Welcome, '.$user->first_name.'! Your account is ready.');
    }

    /** Signs the current account out and reopens the same invitation, so the invited person can carry on. */
    public function signOut(Request $request, string $token): RedirectResponse
    {
        AuditLog::record('auth.logout', $request->user()->email.' logged out');
        SignOut::end($request);

        return redirect()->route('invitation.show', ['token' => $token]);
    }
}
