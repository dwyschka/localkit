<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\Button;
use App\Homeassistant\Number;
use App\Homeassistant\Sensor;

/**
 * The feed button, the desiccant reset button, the desiccant durability
 * entity and the derived "next desiccant change in days" sensor that all four
 * feeders publish with identical settings.
 *
 * `desiccantNextChange` is not firmware input: it is written by the
 * consumables bookkeeping, and the sensor's value template turns its
 * timestamp into a day count. It belongs next to `desiccantDurability`
 * because the two are always present together - the reset button and the
 * countdown are the same feature, and a device without one has neither.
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

    #[Sensor(
        technicalName: 'durability_in_days',
        name: 'Next Desiccant Change in Days',
        icon: 'mdi:update',
        unitOfMeasurement: 'd',
        valueTemplate: '{{ ((value_json.consumables.desiccantNextChange - as_timestamp(now())) / 86400) | round(1) }}',
        entityCategory: 'diagnostic'
    )]
    public int $desiccantNextChange;
}
