<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives the session cookie its own name over https.
 *
 * Cookies belong to the host, not the port, and the image serves the panel on
 * both (8080 http, 8081 https). Over https the session cookie is Secure, and a
 * browser holding that one neither sends it over http nor lets http overwrite
 * it - so every http request started a new session and every form failed with
 * "This page has expired" (419). Separate names keep the two apart.
 *
 * Global and appended, so it runs after TrustProxies (a proxy's
 * X-Forwarded-Proto decides isSecure()) and before StartSession. The name is
 * set on the store as well as in the config, because the store can be built
 * earlier (Filament's global PublishNotifications) and keeps the name it got.
 */
class SeparateSecureSessionCookie
{
    public const SUFFIX = '_secure';

    public function handle(Request $request, Closure $next): Response
    {
        $name = (string) config('session.cookie');

        if ($request->isSecure() && ! str_ends_with($name, self::SUFFIX)) {
            config(['session.cookie' => $name . self::SUFFIX]);
            app('session')->driver()->setName($name . self::SUFFIX);
        }

        return $next($request);
    }
}
