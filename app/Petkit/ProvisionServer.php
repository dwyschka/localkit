<?php

namespace App\Petkit;

/**
 * The address a device is told to send its API calls to.
 *
 * Resolved in one place because three answers have to agree: the BLE wizard
 * opens with it, and both `dev_serverinfo` answers - the HTTP one a device
 * polls and the MQTT one the broker pushes - hand it back. They disagreed once
 * already: the wizard's own default was not what `dev_serverinfo` returned, so
 * a device provisioned over Bluetooth was later moved off the server it had
 * just signed up to (see DevServerinfoResource).
 *
 * Precedence, most explicit first:
 *
 *   1. PETKIT_PROVISION_SERVER - a whole URL. The only knob that can say what
 *      the two below cannot: an https endpoint, a port, a reverse proxy name.
 *   2. PETKIT_LOCAL_IP - this host's LAN address, the knob from before BLE
 *      provisioning existed. A bare host, wrapped in http://.../6/ below.
 *   3. http://api-eu.petkt.com/6/ - PetKit's own European API.
 *
 * The `/6/` suffix is not decoration. The device appends its paths to this URL
 * verbatim, and every device route lives under that prefix (routes/api.php).
 * PetKit's own value is http://api.eu-pet.com/6/ for the same reason, and the
 * captured requests in tests/Http point at https://api-eu.petkt.com/6/... .
 * An operator-supplied PETKIT_PROVISION_SERVER is taken as given - it is a
 * whole URL, so rewriting it would only be guessing.
 */
class ProvisionServer
{
    /** PetKit's European API, `/6/` included - see the class comment. */
    public const DEFAULT = 'http://api-eu.petkt.com/6/';

    /** The address a device in this installation should be pointed at. */
    public static function resolve(): string
    {
        $configured = trim((string) config('petkit.provision_server'));

        if ($configured !== '') {
            return self::sanitize($configured);
        }

        $host = trim((string) config('petkit.local_ip'));

        if ($host !== '') {
            // A scheme is tolerated here, so pasting a URL into the older knob
            // does what it reads like rather than producing a nonsense address.
            return self::sanitize(str_contains($host, '://') ? $host : 'http://'.$host.'/6/');
        }

        return self::DEFAULT;
    }

    /**
     * $candidate if a device could call it, else $fallback (the default when
     * none is given). A scheme other than http(s) is rejected rather than
     * rewritten: the device speaks HTTP, so anything else is not something to
     * guess at.
     *
     * The fallback is a parameter rather than always DEFAULT on purpose: a
     * field left empty in the wizard belongs to this installation, so falling
     * back to PetKit's API would hand the device to the cloud instead of to the
     * panel it is being provisioned from.
     */
    public static function sanitize(string $candidate, ?string $fallback = null): string
    {
        $fallback ??= self::DEFAULT;
        $candidate = trim($candidate);

        if ($candidate === '' || ! filter_var($candidate, FILTER_VALIDATE_URL)) {
            return $fallback;
        }

        return in_array(parse_url($candidate, PHP_URL_SCHEME), ['http', 'https'], true)
            ? $candidate
            : $fallback;
    }
}
