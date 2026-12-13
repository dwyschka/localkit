<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\HASwitch;

/**
 * The night vision and microphone switches shared by every device with a
 * camera.
 *
 * `camera` and `pet_detection` look like they belong here too, but they are
 * not byte-identical and the difference is a name Home Assistant displays:
 * EversweetUltra says "Camera" where the others say "Camera Switch", and the
 * feeders say "Pet Visit Detection" where the litter boxes say "Pet Appearance
 * Detection". Those stay in the classes so no device's entity is renamed by a
 * refactor.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasCameraEntities
{
    #[HASwitch(
        technicalName: 'night',
        name: 'Night Vision',
        commandTopic: 'setting/set',
        icon: 'mdi:moon-new',
        valueTemplate: '{{ value_json.settings.night }}',
        commandTemplate: '{"night":{{ value }}}',
        payloadOn: true,
        payloadOff: false,
        stateOn: true,
        stateOff: false,
        entityCategory: 'config'
    )]
    public bool $night;

    #[HASwitch(
        technicalName: 'microphone',
        name: 'Microphone',
        commandTopic: 'setting/set',
        icon: 'mdi:microphone',
        valueTemplate: '{{ value_json.settings.microphone }}',
        commandTemplate: '{"microphone":{{ value }}}',
        payloadOn: true,
        payloadOff: false,
        stateOn: true,
        stateOff: false,
        entityCategory: 'config'
    )]
    public bool $microphone;
}
