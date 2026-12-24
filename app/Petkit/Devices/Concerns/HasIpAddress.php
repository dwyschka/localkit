<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Sensor;

/**
 * The IP address entity.
 *
 * Separate from HasCameraStream because several devices have an IP address
 * without having a camera stream: PurobotMax (typed into the panel, read by
 * the telnet helper), and the ESP32 devices (learned from the broker, see
 * MQTT\Localkit::setDeviceStatus()) which never report one in their state
 * payload. Every other device that has this entity also has the stream, so
 * the two traits are used together there.
 *
 * The value is nullable: a device that has just been provisioned has no known
 * address, and the entity publishes "unknown" until one is learned.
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
    public ?string $ipAddress;
}
