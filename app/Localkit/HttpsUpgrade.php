<?php

namespace App\Localkit;

use Illuminate\Http\Request;

/**
 * The "you are on plain HTTP" hint: this same page over https, if there is one.
 *
 * The container serves both - HTTP on 80 and HTTPS on 443 with the self-signed
 * certificate built into the image (certs/server.crt, copied to
 * /etc/ssl/private/self-signed-web.*) - but which of the two a browser lands on
 * is up to whoever typed the address, so a panel being used over plain HTTP
 * never mentioned that it did not have to be.
 *
 * Two things make the link less trivial than a scheme swap:
 *
 * The port. Swapping only the scheme keeps whatever port was in use, and the
 * reference deployment in docker-compose.yml publishes 8080:80 and 8081:443 -
 * so https://host:8080 is the HTTP port with a TLS handshake shouted at it, and
 * it fails. The code therefore cannot assume anything about the mapping: the
 * port comes from LOCALKIT_HTTPS_PORT, which docker-compose.yml sets to 8081
 * because it is the file that knows the mapping. Unset (a standard 80/443
 * deployment, or a reverse proxy terminating TLS), the request's own port is
 * kept when it is non-standard - the symmetric 8443:443 case - and dropped at
 * 80/443. LOCALKIT_HTTPS_PORT=0 turns the hint off for a deployment with no
 * HTTPS side at all.
 *
 * The host. Left as the request carries it, so a panel reached by LAN address
 * offers that address and one reached by name offers the name.
 *
 * Pure, given the request and config('localkit.https'): no browser and no
 * server are needed to test what it makes of either.
 */
class HttpsUpgrade
{
    /** Ports that mean "the scheme's own default", so the link carries none. */
    private const DEFAULT_PORTS = [80, 443];

    /**
     * The URL of this page over https, or null when there is nothing to offer.
     *
     * Null covers three cases: the request is already secure, the hint is
     * switched off, and the panel is being looked at over a loopback address -
     * a certificate warning banner on a machine talking to itself is noise, and
     * there is no one else to tell.
     */
    public static function urlFor(Request $request): ?string
    {
        if ($request->isSecure() || ! self::enabled()) {
            return null;
        }

        $host = trim($request->getHost());

        if ($host === '' || in_array(trim($host, '[]'), ['localhost', '127.0.0.1', '::1'], true)) {
            return null;
        }

        $port = self::port($request);
        $path = '/'.ltrim($request->getRequestUri(), '/');

        return 'https://'.$host.($port === '' ? '' : ':'.$port).$path;
    }

    /**
     * Whether to offer the hint at all. LOCALKIT_HTTPS_PORT=0 is the switch: a
     * deployment without an HTTPS side has nothing to point at, and a banner
     * linking to a closed port is worse than no banner.
     */
    public static function enabled(): bool
    {
        return (string) self::configuredPort() !== '0';
    }

    /**
     * The configured https port, or null when it is left to the request.
     */
    private static function configuredPort(): ?string
    {
        // A value in .env arrives as a string, so an empty one means "not set"
        // rather than "port 0" - the latter would be a port with no scheme.
        $port = trim((string) config('localkit.https.port'));

        return $port === '' ? null : $port;
    }

    /**
     * The port the link should carry, or '' when it should carry none.
     */
    private static function port(Request $request): string
    {
        $configured = self::configuredPort();

        if ($configured !== null) {
            return in_array((int) $configured, self::DEFAULT_PORTS, true) ? '' : $configured;
        }

        $port = (int) $request->getPort();

        return in_array($port, self::DEFAULT_PORTS, true) ? '' : (string) $port;
    }
}
