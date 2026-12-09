<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * Ending a signed-in session, the same way everywhere (logout, a deactivated account, switching account from an
 * invitation link), following the OWASP session-management guidance: the session is destroyed server side, a new
 * session ID and CSRF token are issued, and the old session can never be used again.
 *
 * It also keeps a small "was signed in" marker cookie. It holds only the account's ID, encrypted like every cookie,
 * and lets the next login tell an expired session apart from a first visit, and refuse a page queued by someone else.
 */
class SignOut
{
    /** Name of the marker cookie set at sign-in and removed at sign-out. */
    public const MARKER = 'gtavm_signed_in';

    /** How long the marker outlives the session, so an expired session can still be explained (30 days). */
    private const MARKER_MINUTES = 60 * 24 * 30;

    /** Session key left in the fresh, signed-out session, so the next guest redirect can say why. */
    public const SIGNED_OUT = 'auth.signed_out';

    public static function end(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(self::SIGNED_OUT, true);
        Cookie::queue(Cookie::forget(self::MARKER));
    }

    /** Called on every sign-in (password, remember-me, invitation, registration). */
    public static function markSignedIn(User $user): void
    {
        Cookie::queue(Cookie::make(self::MARKER, (string) $user->id, self::MARKER_MINUTES, httpOnly: true, sameSite: 'lax'));
    }

    /** The account ID the browser was last signed in as, if its marker is still there. */
    public static function previousUserId(Request $request): ?int
    {
        $value = $request->cookie(self::MARKER);

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * The message for a signed-out visitor sent to the login page from a protected page, or null for a first visit.
     */
    public static function reasonFor(Request $request): ?string
    {
        if ($request->hasSession() && $request->session()->get(self::SIGNED_OUT)) {
            return 'You have logged out. Log in again to open that page.';
        }

        return self::previousUserId($request) !== null ? 'Your session has expired. Please log in again.' : null;
    }
}
