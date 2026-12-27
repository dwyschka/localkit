<?php

namespace App\Http\Middleware;

use App\Localkit\HttpsUpgrade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a browser that opens the panel over plain http to the same page over
 * https.
 *
 * Only in the panel's own middleware stack: devices speak plain http and are
 * never redirected - neither the API under /6/ nor the routes in web.php they
 * call (object storage, firmware repository, pet pictures).
 *
 * Where to go is HttpsUpgrade's call, so the redirect follows the same rules as
 * the hint: the configured https port, nothing on a loopback address, nothing
 * with LOCALKIT_HTTPS_PORT=0. LOCALKIT_HTTPS_REDIRECT=false keeps the hint
 * alone, for a proxy in front that is not trusted and would otherwise loop.
 *
 * GET and HEAD only, because a redirected POST loses its body. 302, because a
 * browser keeps a 301 long after the port or the setting changes.
 */
class RedirectPanelToHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('localkit.https.redirect') && $request->isMethodSafe()) {
            $url = HttpsUpgrade::urlFor($request);

            if ($url !== null) {
                return redirect()->away($url);
            }
        }

        return $next($request);
    }
}
