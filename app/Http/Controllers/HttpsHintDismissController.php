<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Remember, for this session, that the "you are on plain HTTP" hint was
 * dismissed (see resources/views/filament/partials/https-hint.blade.php).
 *
 * A plain POST and redirect rather than an Alpine toggle: the hint also greets
 * the login page, which is a Livewire component with nothing of its own to
 * call, and a round trip is cheap for something that happens once a session.
 *
 * Session-scoped on purpose. A browser that remembered would keep the hint
 * hidden after a certificate was set up, which is exactly when it is worth
 * seeing again.
 */
class HttpsHintDismissController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $request->session()->put('localkit.https.hint.dismissed', true);

        return redirect()->to(self::safeReturnPath($request->input('return', '/')));
    }

    /**
     * The path to go back to, limited to this site.
     *
     * The value comes from the browser, so anything that is not a rooted path
     * is ignored - "//elsewhere" and "https://elsewhere" are both other hosts.
     */
    private static function safeReturnPath(mixed $return): string
    {
        $return = is_string($return) ? $return : '';

        if (! str_starts_with($return, '/') || str_starts_with($return, '//')) {
            return '/';
        }

        return $return;
    }
}
