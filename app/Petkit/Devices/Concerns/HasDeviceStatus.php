<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Sensor;

/**
 * The status entities every device publishes: the device's state, its error
 * string and who used it last. Unknown is deliberately absent - it publishes
 * Device Status with a help icon instead of an information one, which is a
 * wording only that device should carry.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasDeviceStatus
{
    #[Sensor(
        technicalName: 'error',
        name: 'Error',
        icon: 'mdi:alert-circle',
        valueTemplate: "{{ 'Ok' if value_json.states.error is none else value_json.states.error }}",
        entityCategory: 'diagnostic'
    )]
    public ?string $error;

    #[Sensor(
        technicalName: 'device_status',
        name: 'Device Status',
        icon: 'mdi:information-outline',
        valueTemplate: '{{ value_json.states.state }}',
        entityCategory: 'diagnostic'
    )]
    public ?string $workingState;

    #[Sensor(
        technicalName: 'last_used_by',
        name: 'Last Used By',
        icon: 'mdi:paw',
        valueTemplate: '{{ value_json.states.lastUsedByName }}',
        entityCategory: 'diagnostic'
    )]
    public ?string $lastUsedByName;
}
