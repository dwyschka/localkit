<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Attributes\SettingSwitch;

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
    #[SettingSwitch(
        technicalName: 'night',
        name: 'Night Vision',
        icon: 'mdi:moon-new',
        valueTemplate: '{{ value_json.settings.night }}',
        commandTemplate: '{"night":{{ value }}}'
    )]
    public bool $night;

    #[SettingSwitch(
        technicalName: 'microphone',
        name: 'Microphone',
        icon: 'mdi:microphone',
        valueTemplate: '{{ value_json.settings.microphone }}',
        commandTemplate: '{"microphone":{{ value }}}'
    )]
    public bool $microphone;
}
