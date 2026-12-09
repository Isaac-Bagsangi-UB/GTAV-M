<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Throwable;

/**
 * Proof that a person owns their sign-in address, with Laravel's own email verification: the VerifyEmail
 * notification, a signed link that expires after auth.verification.expire minutes, and email_verified_at.
 * Every role needs it before using the app (the "verified" middleware); accepting an invitation counts, since the
 * invitation link reached the inbox. Confirming an address never changes a role or an account's status.
 */
class EmailVerificationController extends Controller
{
    public const SENT_MESSAGE = 'A new confirmation link is on its way. Check your inbox and spam folder.';

    public const DELIVERY_FAILED_MESSAGE = 'The confirmation email could not be sent right now. Please try again in a few minutes.';

    public const EXPIRED_MESSAGE = 'That confirmation link has expired. Send a new one below.';

    public const INVALID_MESSAGE = 'That confirmation link is not valid. It may be incomplete or for an earlier address. Send a new one below.';

    public const OTHER_ACCOUNT_MESSAGE = 'That confirmation link belongs to a different account. Log out, then sign in to the account it was sent to.';

    public const CONFIRMED_MESSAGE = 'Thanks, your email address is confirmed.';

    public const ALREADY_CONFIRMED_MESSAGE = 'Your email address is already confirmed.';

    /** "Confirm your email" page, where the verified middleware sends anyone who has not confirmed yet. */
    public function notice(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route($user->homeRoute())->with('status', self::ALREADY_CONFIRMED_MESSAGE);
        }

        return view('auth.verify-email', [
            'maskedEmail' => $user->maskedEmail(),
            'expiresInMinutes' => (int) config('auth.verification.expire', 60),
        ]);
    }

    /**
     * The emailed link. It only works for the signed-in account it was made for, while that address is unchanged,
     * before it expires; once the address is confirmed, opening it again changes nothing.
     */
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = $request->user();

        if (! URL::hasCorrectSignature($request)) {
            return $this->toNotice($user, 'error', self::INVALID_MESSAGE);
        }
        // Says nothing about the other account, not even that it exists.
        if (! hash_equals((string) $user->getKey(), $id)) {
            return $this->toNotice($user, 'error', self::OTHER_ACCOUNT_MESSAGE);
        }
        // The link names the address it was sent to: after an email change, the old link no longer matches.
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->toNotice($user, 'error', self::INVALID_MESSAGE);
        }
        if ($user->hasVerifiedEmail()) {
            return redirect()->route($user->homeRoute())->with('status', self::ALREADY_CONFIRMED_MESSAGE);
        }
        if (! URL::signatureHasNotExpired($request)) {
            return $this->toNotice($user, 'error', self::EXPIRED_MESSAGE);
        }

        $user->markEmailAsVerified();
        event(new Verified($user));
        AuditLog::record('user.email_verified', $user->email.' confirmed their email address', $user);

        return redirect()->route($user->homeRoute())->with('success', self::CONFIRMED_MESSAGE);
    }

    /** "Send a new link" (rate limited by the verification-email limiter). */
    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return redirect()->route($user->homeRoute())->with('status', self::ALREADY_CONFIRMED_MESSAGE);
        }

        return back()->with(...self::sendLink($user) ? ['status', self::SENT_MESSAGE] : ['error', self::DELIVERY_FAILED_MESSAGE]);
    }

    /**
     * Emails a confirmation link. A mail server that refuses is logged (without the link) and reported to the caller
     * instead of failing the request, so nothing claims an email was sent when it was not.
     */
    public static function sendLink(User $user): bool
    {
        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (Throwable $e) {
            Log::error('Email confirmation link could not be sent.', ['user_id' => $user->id, 'error' => $e::class]);

            return false;
        }
    }

    private function toNotice(User $user, string $type, string $message): RedirectResponse
    {
        return $user->hasVerifiedEmail()
            ? redirect()->route($user->homeRoute())->with($type, $message)
            : redirect()->route('verification.notice')->with($type, $message);
    }
}
