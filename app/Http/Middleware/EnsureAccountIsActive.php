<?php

namespace App\Http\Middleware;

use App\Support\SignOut;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out anyone whose account was suspended or deactivated while they were signed in (deny by default: only an
 * active account may use the application), so the change takes effect on the next request rather than when the
 * session expires.
 */
class EnsureAccountIsActive
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isActive()) {
            if ($request->is('api/*') || $request->expectsJson()) {
                abort(403, $user->blockedMessage());
            }

            $message = $user->blockedMessage();
            SignOut::end($request);

            return redirect()->route('login')->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
