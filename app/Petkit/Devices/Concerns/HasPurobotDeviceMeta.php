<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\BinarySensor;
use App\Homeassistant\Sensor;

/**
 * The device metadata the three Purobot litter boxes report about themselves:
 * the "light" state indicator, share-open and multi-config flags, auto
 * upgrade, service status and hertz.
 *
 * Read-only: none of these is a `property/set` key on any of the three
 * firmwares, they come back in `/dev_only_iot_device_info` and the state
 * reports. The "light" sensor is a state indicator (the device's own light is
 * on), not a switch - the switchable ones are in HasPurobotCamera.
 *
 * PurobotMax (T5) publishes all six identically to T6/T7, which is why they
 * are not part of HasPurobotCamera - that trait is the settings the two
 * camera-equipped litter boxes share, and T5 lacks most of those.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasPurobotDeviceMeta
{
    #[BinarySensor(
        technicalName: 'lightning',
        name: 'Light',
        icon: 'mdi:lightbulb',
        deviceClass: 'light',
        valueTemplate: '{{ value_json.states.lightning }}',
        entityCategory: 'diagnostic',
        payloadOn: '1',
        payloadOff: '0'
    )]
    public bool $lightning;

    // Device meta (kept for signup / device info payloads)
    #[BinarySensor(
        technicalName: 'share_open',
        name: 'Share Open',
        icon: 'mdi:toggle-switch',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.shareOpen }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $shareOpen;

    #[BinarySensor(
        technicalName: 'multi_config',
        name: 'Multi Config',
        icon: 'mdi:toggle-switch',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.multiConfig }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $multiConfig;

    #[BinarySensor(
        technicalName: 'auto_upgrade',
        name: 'Auto Upgrade',
        icon: 'mdi:cloud-download',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.autoUpgrade }}',
        payloadOn: true,
        payloadOff: false
    )]
    public bool $autoUpgrade;

    #[Sensor(
        technicalName: 'service_status',
        name: 'Service Status',
        icon: 'mdi:information-outline',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.serviceStatus }}'
    )]
    public int $serviceStatus;

    #[Sensor(
        technicalName: 'hertz',
        name: 'Hertz',
        icon: 'mdi:repeat',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.hertz }}'
    )]
    public int $hertz;
}
