<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Throwable;

/**
 * Forgotten-password flow on Laravel's password broker: an emailed single-use link that expires after 60 minutes.
 *
 * The page never tells whether an address has an account: the same answer, in about the same time, for every
 * well-formed address. The only exception is a mail server that refused the message, which is reported instead of
 * claiming the email was sent.
 */
class PasswordResetController extends Controller
{
    /** Every request takes at least this long, so a registered address (which sends an email) is not slower to answer. */
    public const MINIMUM_RESPONSE_MICROSECONDS = 800_000;

    public const SENT_MESSAGE = 'If an account exists with the email address you entered, a password reset link has been sent. Please check your inbox and spam folder.';

    public const DELIVERY_FAILED_MESSAGE = 'We could not send the email just now. Please try again in a few minutes.';

    public const INVALID_LINK_MESSAGE = 'This reset link is invalid, has expired or has already been used. Request a new one below.';

    public function request(): View
    {
        return view('auth.forgot-password', ['expiresInMinutes' => $this->expiresInMinutes()]);
    }

    public function email(Request $request, Timebox $timebox): RedirectResponse
    {
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:255']], [
            'email.required' => 'Enter the email address of your account.',
            'email.email' => 'Enter a valid email address, like name@example.com.',
            'email.max' => 'An email address can be at most 255 characters.',
        ]);

        $delivered = $timebox->call(fn () => $this->sendResetLink($data['email']), self::MINIMUM_RESPONSE_MICROSECONDS);

        if (! $delivered) {
            return back()->withInput()->withErrors(['delivery' => self::DELIVERY_FAILED_MESSAGE]);
        }

        // Same answer whether the address has an account, has none, or already received a link in the last minute.
        return redirect()->route('password.request')->with('reset_link_requested', true);
    }

    public function edit(Request $request, string $token): View
    {
        $email = (string) $request->query('email', '');
        $broker = Password::broker();
        $user = $email !== '' ? $broker->getUser(['email' => $email]) : null;

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $email,
            // An unknown address and a wrong, used or expired token look the same, so the link reveals no account.
            'linkIsValid' => $user !== null && $broker->tokenExists($user, $token),
            'expiresInMinutes' => $this->expiresInMinutes(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->merge(['email' => User::normalizeEmail($request->string('email')->toString())]);
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::reset($data + ['password_confirmation' => $request->input('password_confirmation')], function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            // The link reached their inbox, so the address is theirs (this also completes an invitation not yet accepted).
            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            event(new PasswordReset($user));
            AuditLog::record('auth.password_reset', 'Password reset completed for '.$user->email, $user);
        });

        if ($status !== Password::PASSWORD_RESET) {
            // Back to the link's page, which now explains that the link no longer works.
            return back()->withErrors(['token' => self::INVALID_LINK_MESSAGE]);
        }

        return redirect()->route('login')->with('success', 'Your password has been changed. Log in with your new password.');
    }

    /**
     * Creates the token and emails the link when the address has an account; does nothing otherwise. The broker keeps
     * one token per account (a new request replaces the old link) and refuses a second request within a minute.
     *
     * @return bool false only when the mail server refused a message the application tried to send
     */
    private function sendResetLink(string $email): bool
    {
        $delivered = true;

        Password::sendResetLink(['email' => $email], function (User $user, string $token) use (&$delivered) {
            try {
                $user->sendPasswordResetNotification($token);
            } catch (Throwable $e) {
                $delivered = false;
                // A link nobody received must not stay usable, and the person can ask again straight away.
                Password::broker()->deleteToken($user);
                // Never the token or the exception's stack trace (its arguments would include the token).
                Log::error('Password reset email could not be sent.', [
                    'user_id' => $user->id,
                    'error' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        });

        return $delivered;
    }

    private function expiresInMinutes(): int
    {
        return (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
    }
}
