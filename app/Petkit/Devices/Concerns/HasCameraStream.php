<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Sensor;
use App\Management\Rtsp;

/**
 * The derived RTSP URL every camera equipped device publishes.
 *
 * The IP address entity lives in HasIpAddress instead, because PurobotMax has
 * one without having a stream; this trait includes it for the camera devices
 * that need both.
 *
 * Every camera device serves one stream on its local IP, so `streamUrl()` is
 * the same three lines in all of them - the URL itself is built by Rtsp from
 * `$ipAddress`, never stored, so it follows the device across DHCP leases.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasCameraStream
{
    use HasIpAddress;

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
