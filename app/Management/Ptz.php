<?php

namespace App\Management;

use App\Models\Device;
use App\Petkit\Interfaces\HasPtz;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pan control for devices with a motor ({@see HasPtz}).
 *
 * raptor's `rptz -s` listens on the device's IP and turns each
 * `GET /ptz?cmd=<verb>&password=<password>` into one dispatch message for the
 * vendor's `ctrl` daemon. It keeps no state, so neither does this class: one
 * call here is one request there.
 *
 * The browser never talks to the device directly. The panel is not
 * necessarily on the device's LAN, and the password would otherwise end up in
 * the page source - so the UI posts to localkit (see CameraPtzController) and
 * the request to the device is made from here.
 *
 * rptz answers "sent", never "moved": ctrl replies to the vendor's agora
 * client, not to us. A 200 means the message reached ctrl's queue, nothing
 * more.
 */
class Ptz
{
    public const COMMANDS = ['left', 'right', 'stop', 'rotate'];

    public function supports(Device $device): bool
    {
        return $device->configuration() instanceof HasPtz;
    }

    public function available(Device $device): bool
    {
        return $this->supports($device) && $this->deviceIp($device) !== null;
    }

    /**
     * Root-relative URL the UI posts commands to, or null when the device
     * cannot pan (no motor, or no IP yet) - the view renders no controls then.
     */
    public function controlUrl(Device $device): ?string
    {
        if (! $this->available($device)) {
            return null;
        }

        return route('camera.ptz', ['device' => $device->getKey()], absolute: false);
    }

    /**
     * Send one command to the device's rptz server.
     *
     * @return array{ok: bool, status: int, error?: string}
     */
    public function send(Device $device, string $command): array
    {
        if (! in_array($command, self::COMMANDS, true)) {
            return ['ok' => false, 'status' => 400, 'error' => 'unknown command'];
        }

        $ip = $this->deviceIp($device);

        if (! $this->supports($device) || $ip === null) {
            return ['ok' => false, 'status' => 503, 'error' => 'device has no pan motor or no IP address'];
        }

        $url = sprintf('http://%s:%d/ptz', $ip, config('camera.ptz.port'));

        try {
            $response = Http::timeout((int) config('camera.ptz.timeout'))
                ->get($url, [
                    'cmd' => $command,
                    'password' => (string) config('camera.ptz.password'),
                ]);
        } catch (ConnectionException $e) {
            // Never log the URL with its query - it carries the password.
            Log::warning('[Camera] PTZ request failed', [
                'device' => $device->getKey(),
                'cmd' => $command,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'status' => 502, 'error' => 'rptz on the device is not reachable'];
        }

        if (! $response->successful()) {
            $error = $response->json('error') ?? $response->reason();

            Log::warning('[Camera] PTZ request refused', [
                'device' => $device->getKey(),
                'cmd' => $command,
                'status' => $response->status(),
                'error' => $error,
            ]);

            return ['ok' => false, 'status' => 502, 'error' => (string) $error];
        }

        return ['ok' => true, 'status' => 200];
    }

    private function deviceIp(Device $device): ?string
    {
        $ip = $device->configuration['states']['ipAddress'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }
}
