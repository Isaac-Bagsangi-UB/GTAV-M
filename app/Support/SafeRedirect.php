<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Where to send someone after they log in.
 *
 * Laravel remembers the protected page a signed-out visitor tried to open ("intended" URL). It is only followed when
 * it is a page of this site, reachable with GET, open to the role of the person who just logged in, and queued by
 * that same person: if the browser was last signed in as someone else, the page they had open is dropped. Anything
 * else falls back to the person's own home screen, so the redirect can never point off-site (no open redirect).
 */
class SafeRedirect
{
    public static function afterLogin(Request $request, User $user): string
    {
        $home = route($user->homeRoute());
        $intended = $request->session()->pull('url.intended');
        $previousUser = SignOut::previousUserId($request);

        if (! is_string($intended) || ($previousUser !== null && $previousUser !== $user->id)) {
            return $home;
        }

        return self::isAllowedFor($intended, $user) ? $intended : $home;
    }

    public static function isAllowedFor(string $url, User $user): bool
    {
        $root = rtrim(url('/'), '/');
        if ($url !== $root && ! Str::startsWith($url, $root.'/')) {
            return false;
        }

        try {
            $route = Route::getRoutes()->match(Request::create($url, 'GET'));
        } catch (HttpException) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if ($middleware === 'guest') {
                return false;
            }
            if (Str::startsWith($middleware, 'role:') && ! $user->hasRole(...explode(',', Str::after($middleware, 'role:')))) {
                return false;
            }
        }

        return true;
    }
}
