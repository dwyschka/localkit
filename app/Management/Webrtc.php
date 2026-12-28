<?php

namespace App\Management;

use App\Models\Device;
use App\Petkit\Interfaces\HasSpeaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WebRTC live view for cameras running raptor's `rwd`.
 *
 * Only the signalling passes through localkit: the browser posts its SDP offer
 * here, we hand it to the device's WHIP endpoint and return the answer. The
 * media then flows directly between device and browser over UDP. Relaying the
 * offer keeps the device free of a certificate the browser would have to trust
 * - an HTTPS panel may not talk to a plain HTTP device.
 *
 * Not every camera has rwd, and a viewer outside the device's network cannot
 * receive its media, so the player falls back to the MPEG-TS stream (see
 * CameraLiveController) whenever this does not work out.
 */
class Webrtc
{
    /** rwd's session ids: 16 random bytes in hex. */
    public const SESSION_PATTERN = '[0-9a-f]{32}';

    /**
     * Root-relative URL the player posts its offer to, or null when WebRTC is
     * switched off or the device has no IP yet.
     */
    public function offerUrl(Device $device): ?string
    {
        if (! config('camera.webrtc.enabled') || $this->deviceIp($device) === null) {
            return null;
        }

        return route('camera.whip', ['device' => $device->getKey()], absolute: false);
    }

    /** The device's own WHIP URL, for other players. Null like offerUrl(). */
    public function url(Device $device): ?string
    {
        $ip = $this->deviceIp($device);

        return config('camera.webrtc.enabled') && $ip !== null ? $this->endpoint($ip) : null;
    }

    /** Whether the live view may offer to talk through the camera. */
    public function canTalk(Device $device): bool
    {
        return $this->offerUrl($device) !== null && $device->configuration() instanceof HasSpeaker;
    }

    /**
     * Hand an SDP offer to the device.
     *
     * @return array{sdp: string, session: string}|null null when the device does not answer it
     */
    public function connect(Device $device, string $offer): ?array
    {
        $ip = $this->deviceIp($device);

        if (! config('camera.webrtc.enabled') || $ip === null) {
            return null;
        }

        try {
            $response = $this->request()
                ->withBody($offer, 'application/sdp')
                ->post($this->endpoint($ip).'?stream=0');
        } catch (ConnectionException) {
            // The normal case for a camera without rwd, so not worth a warning.
            Log::debug('[Camera] No WebRTC on the device', ['device' => $device->getKey()]);

            return null;
        }

        if ($response->status() !== 201
            || ! preg_match('~/whip/('.self::SESSION_PATTERN.')$~', $response->header('Location'), $match)) {
            Log::warning('[Camera] WebRTC offer refused', [
                'device' => $device->getKey(),
                'status' => $response->status(),
            ]);

            return null;
        }

        return ['sdp' => $response->body(), 'session' => $match[1]];
    }

    /**
     * End a session. The device would notice a gone viewer only after 30
     * seconds and keep sending until then.
     */
    public function disconnect(Device $device, string $session): void
    {
        $ip = $this->deviceIp($device);

        if ($ip === null) {
            return;
        }

        try {
            $this->request()->delete($this->endpoint($ip).'/'.$session);
        } catch (ConnectionException) {
            // Expires on its own.
        }
    }

    private function request(): \Illuminate\Http\Client\PendingRequest
    {
        $timeout = (int) config('camera.webrtc.timeout');

        $username = (string) config('camera.webrtc.username');
        $password = (string) config('camera.webrtc.password');

        return Http::connectTimeout($timeout)->timeout($timeout)
            // rwd only asks for a login when it has both.
            ->when($username !== '' && $password !== '', fn ($request) => $request->withBasicAuth($username, $password));
    }

    private function endpoint(string $ip): string
    {
        return sprintf('http://%s:%d/whip', $ip, config('camera.webrtc.port'));
    }

    private function deviceIp(Device $device): ?string
    {
        $ip = $device->configuration['states']['ipAddress'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }
}
