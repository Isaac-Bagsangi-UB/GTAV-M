<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\NewAccountRegistered;
use App\Rules\DeliverableEmail;
use App\Support\Recipients;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Public sign-up creates a Corporate Attendee or a Guest Speaker.
     * Managers, gate staff and administrators are created by an administrator.
     */
    public function store(Request $request): RedirectResponse
    {
        // One spelling per address, so "Ana@X.com" is recognised as the existing "ana@x.com".
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);
        $data = $request->validate([
            'role' => ['required', Rule::in([User::ROLE_ATTENDEE, User::ROLE_SPEAKER])],
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => ['bail', 'required', 'email', 'max:255', 'unique:users,email', new DeliverableEmail],
            'company' => ['required', 'string', 'max:160'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'terms' => ['accepted'],
        ]);

        try {
            $user = User::create(collect($data)->except('terms')->all());
        } catch (UniqueConstraintViolationException) {
            // A second sign-up with the same address finished first (double click, two tabs): the database kept one.
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        AuditLog::record('user.registered', $user->email.' created a '.$user->roleLabel().' account', $user);
        Notification::send(Recipients::administrators(), new NewAccountRegistered($user));

        // Their area opens once they confirm the address from the emailed link.
        if (! EmailVerificationController::sendLink($user)) {
            return redirect()->route('verification.notice')->with('error', EmailVerificationController::DELIVERY_FAILED_MESSAGE);
        }

        return redirect()->route('verification.notice')
            ->with('status', 'Welcome, '.$user->first_name.'. We emailed a link to '.$user->email.': open it to confirm your address and open your account.');
    }
}
