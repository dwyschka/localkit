<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Button;
use App\Homeassistant\Number;

/**
 * The feed button, the desiccant reset button and the desiccant durability
 * entity that all four feeders publish with identical settings.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasFeedersDesiccant
{
    #[Button(
        technicalName: 'action_feed',
        name: 'Feed',
        commandTopic: 'action/start',
        icon: 'mdi:information-outline',
        commandTemplate: '{"action": "feed"}',
        availabilityTemplate: 'online',
    )]
    private $actionFeed = 1;

    #[Button(
        technicalName: 'action_reset_desiccant',
        name: 'Reset Desiccant',
        commandTopic: 'action/start',
        icon: 'mdi:diamond-stone',
        commandTemplate: '{"action": "reset_desiccant"}',
        availabilityTemplate: 'online',
    )]
    private $actionResetDesiccant = 1;

    #[Number(
        technicalName: 'desiccant_durability',
        name: 'Desiccant Durability',
        commandTopic: 'setting/set',
        icon: 'mdi:diamond-stone',
        valueTemplate: '{{ value_json.consumables.desiccantDurability }}',
        commandTemplate: '{"desiccantDurability":{{ value }}}',
        payloadOn: true,
        payloadOff: false,
        entityCategory: 'config',
        min: 0,
        max: 90,
        step: 1
    )]
    public int $desiccantDurability;
}
