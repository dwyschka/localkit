<?php

namespace App\Petkit\Devices\Concerns;

use App\Homeassistant\HASwitch;
use App\Homeassistant\Number;
use App\Homeassistant\Select;
use App\Homeassistant\Sensor;

/**
 * The cleaning settings the three self-cleaning litter boxes publish with
 * identical entity definitions.
 *
 * PuraMax, PurobotCrystal (T7) and PurobotUltra (T6) each carried a
 * byte-identical copy of all seven blocks below: the litter type code, the
 * scheduled-cleaning flag, the repeat/kitten switches, the two interval
 * selects and the minimum-weight number.
 *
 * `stillTime`'s options come from DelayedCleaningOptions, the same list the
 * panel dropdown reads, so the entity and the dropdown cannot drift. The
 * `autoIntervalMin` list stays the firmware's own 8 values - see
 * CleaningIntervalOptions, which owns that list for both `autoIntervalMin`
 * and PuraMax's `stopTime`.
 *
 * Property attributes are read by reflection (AutoDiscoveryService), and a
 * property declared in a trait reports the using class as its declaring class,
 * so Home Assistant discovery and DeviceConfigurationIntegrityTest see these
 * exactly as if they had been written in the class.
 */
trait HasLitterBoxCleaning
{
    #[Sensor(
        technicalName: 'type_code',
        name: 'Type Code',
        icon: 'mdi:identifier',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.typeCode }}'
    )]
    public int $typeCode;

    #[Sensor(
        technicalName: 'fixed_time_clear',
        name: 'Scheduled Cleaning',
        icon: 'mdi:calendar-clock',
        entityCategory: 'diagnostic',
        valueTemplate: '{{ value_json.settings.fixedTimeClear }}'
    )]
    public int $fixedTimeClear;

    #[HASwitch(
        technicalName: 'avoid_repeat',
        name: 'Avoid Repeated Cleaning',
        commandTopic: 'setting/set',
        icon: 'mdi:repeat',
        valueTemplate: '{{ value_json.settings.avoidRepeat }}',
        commandTemplate: '{"avoidRepeat":{{ value }}}',
        payloadOn: true,
        payloadOff: false,
        stateOn: true,
        stateOff: false,
        entityCategory: 'config'
    )]
    public bool $avoidRepeat;

    #[HASwitch(
        technicalName: 'kitten',
        name: 'Kitten Protection',
        commandTopic: 'setting/set',
        icon: 'mdi:cat',
        valueTemplate: '{{ value_json.settings.kitten }}',
        commandTemplate: '{"kitten":{{ value }}}',
        payloadOn: true,
        payloadOff: false,
        stateOn: true,
        stateOff: false,
        entityCategory: 'config'
    )]
    public bool $kitten;

    #[Select(
        technicalName: 'auto_interval_min',
        name: 'Time Interval Of Each Cleaning',
        options: ['0', '30', '60', '300', '600', '900', '1800', '3600'],
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.autoIntervalMin }}',
        commandTemplate: '{"autoIntervalMin": {{value}}}',
        entityCategory: 'config'
    )]
    public int $autoIntervalMin;

    #[Select(
        technicalName: 'still_time',
        name: 'Delayed Cleaning',
        options: DelayedCleaningOptions::VALUES,
        commandTopic: 'setting/set',
        icon: 'mdi:timer-outline',
        valueTemplate: '{{ value_json.settings.stillTime }}',
        commandTemplate: '{"stillTime": {{value}}}',
        entityCategory: 'config'
    )]
    public int $stillTime;

    #[Number(
        technicalName: 'lightest',
        name: 'Minimum Weight',
        commandTopic: 'setting/set',
        icon: 'mdi:scale',
        valueTemplate: '{{ value_json.settings.lightest }}',
        commandTemplate: '{"lightest":{{ value }}}',
        entityCategory: 'config',
        min: 0,
        max: 10000,
        step: 1
    )]
    public int $lightest;
}
