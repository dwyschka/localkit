<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Sensor;

/**
 * The IP address entity.
 *
 * Separate from HasCameraStream because PurobotMax (T5) has an IP address -
 * typed into the panel and read by the telnet/stream helpers - but no camera
 * stream and no snapshot, and must not start implementing Snapshot to get one
 * property. Every other device that has this entity also has the stream, so
 * the two traits are used together there.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see this
 * exactly as if it had been written in the class.
 */
trait HasIpAddress
{
    #[Sensor(
        technicalName: 'ip_address',
        name: 'IP Address',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.states.ipAddress }}',
        entityCategory: 'diagnostic'
    )]
    public string $ipAddress;
}
