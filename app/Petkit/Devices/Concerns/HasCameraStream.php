<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Sensor;
use App\Management\Rtsp;
use Illuminate\Support\Facades\Storage;

/**
 * The two things every camera equipped device needs to publish its stream: the
 * IP address Home Assistant shows, the derived RTSP URL, and the snapshot
 * hand-off to `LocalkitHomeassistant`.
 *
 * Every camera device serves one stream on its local IP, so `streamUrl()` is
 * the same three lines in all of them - the URL itself is built by Rtsp from
 * `$ipAddress`, never stored, so it follows the device across DHCP leases.
 *
 * `toSnapshot()` is the base64 hand-off of the last snapshot file. It lives
 * here rather than on the Device class because the file name is the
 * configuration's own bookkeeping (TakeSnapshot writes `$configuration->lastSnapshot`).
 * A class using this trait still has to declare `implements Snapshot` - the
 * publishing path in LocalkitHomeassistant goes through `Device`, which
 * delegates here.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasCameraStream
{
    #[Sensor(
        technicalName: 'ip_address',
        name: 'IP Address',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.states.ipAddress }}',
        entityCategory: 'diagnostic'
    )]
    public string $ipAddress;

    /*
     * The device's RTSP URL. Home Assistant's MQTT discovery has no RTSP
     * camera platform, so this cannot become a camera entity on its own - it is
     * published as a diagnostic sensor so the URL can be pasted into a
     * generic/ffmpeg camera. Derived from $ipAddress in toArray(), never stored
     * by the device.
     */
    #[Sensor(
        technicalName: 'stream_url',
        name: 'Stream URL',
        icon: 'mdi:video-wireless',
        valueTemplate: '{{ value_json.states.stream }}',
        entityCategory: 'diagnostic'
    )]
    public ?string $stream;

    public function toSnapshot(): ?string
    {
        if (is_null($this->lastSnapshot)) {
            return null;
        }

        return base64_encode(Storage::disk('snapshots')->get($this->lastSnapshot));
    }

    /**
     * The device's RTSP URL, or null while we have not learned its IP yet.
     * Derived rather than stored, so it follows the device across DHCP leases.
     */
    private function streamUrl(): ?string
    {
        if (empty($this->ipAddress)) {
            return null;
        }

        return app(Rtsp::class)->urlForIp($this->ipAddress);
    }
}
