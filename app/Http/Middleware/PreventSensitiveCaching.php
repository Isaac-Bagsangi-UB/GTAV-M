<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells browsers and proxies never to store private pages, so after logging out, a session expiring or a different
 * person signing in, the Back and Forward buttons cannot show what was on screen before: the browser has to ask the
 * server again, and the server checks the session and role on that request.
 *
 * It covers every response to a signed-in visitor (dashboards, profiles, registrations, payments, reports, materials,
 * certificates, the gate scanner, API calls made with a token) and the sign-in forms, whose CSRF token must be fresh.
 * Public pages for visitors keep normal caching, and so does any response that set its own policy on purpose (an
 * event's cover photo, a profile picture on a versioned address). Static CSS, JavaScript, fonts and images are
 * files served before Laravel and are untouched.
 */
class PreventSensitiveCaching
{
    /** @var list<string> */
    private const SIGN_IN_FORMS = ['login', 'register', 'password.*', 'invitation.*'];

    /** @param  Closure(Request): (Response)  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $signedInBefore = $this->isSignedIn($request);

        $response = $next($request);

        $private = $signedInBefore || $this->isSignedIn($request) || $request->routeIs(...self::SIGN_IN_FORMS);
        if ($private && ! $this->choseItsOwnCaching($response)) {
            $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT');
        }

        return $response;
    }

    /**
     * A response that set its own policy on purpose keeps it: a public event's cover photo ("public"), or a profile
     * picture on a versioned address ("private, max-age=..."). Laravel's default "no-cache, private" is not a choice.
     */
    private function choseItsOwnCaching(Response $response): bool
    {
        return $response->headers->hasCacheControlDirective('public')
            || (int) $response->headers->getCacheControlDirective('max-age') > 0;
    }

    private function isSignedIn(Request $request): bool
    {
        return $request->bearerToken() !== null || ($request->hasSession() && $request->user() !== null);
    }
}
