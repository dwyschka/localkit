<?php

namespace App\Homeassistant\Attributes;

use App\Homeassistant\HASwitch;
use Attribute;

/**
 * A `SettingSwitch` for a firmware that takes 1/0 instead of true/false.
 *
 * PurobotMax (T5) answers `property/set` with integers: all 33 of its switches
 * send `payload_on: 1` / `payload_off: 0`. They read their state back as JSON
 * booleans (`stateOn: true` / `stateOff: false`) in 32 of them, so that is the
 * default here; `voice` is the one that compares against `1`/`0` and passes
 * those two arguments explicitly.
 *
 * A separate preset rather than 33 overridden sites or a boolean
 * SettingSwitch with per-device casts: the integers are what Home Assistant
 * must receive, and JSON keeps `1` and `true` distinct, so this cannot reuse
 * the boolean preset.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY)]
class SettingSwitchOneZero extends HASwitch
{
    public function __construct(
        public string $technicalName,
        public string $name,
        public string $commandTopic = 'setting/set',
        public string $icon = 'mdi:toggle-switch',
        public ?string $valueTemplate = null,
        public ?string $commandTemplate = null,
        public string|int|bool $payloadOn = 1,
        public string|int|bool $payloadOff = 0,
        public ?string $payloadAvailable = null,
        public mixed $stateOn = true,
        public mixed $stateOff = false,
        public ?string $payloadNotAvailable = null,
        public ?string $availabilityTemplate = null,
        public ?string $availabilityTopic = null,
        public ?string $entityCategory = 'config',
        public bool $optimistic = false,
        public bool $availabilityMode = true,
        public ?string $uniqueId = null,
        public int $qos = 0,
        public bool $retain = false,
        public string $deviceClass = 'switch'
    ) {
        parent::__construct(
            technicalName: $technicalName,
            name: $name,
            commandTopic: $commandTopic,
            icon: $icon,
            valueTemplate: $valueTemplate,
            commandTemplate: $commandTemplate,
            payloadOn: $payloadOn,
            payloadOff: $payloadOff,
            payloadAvailable: $payloadAvailable,
            stateOn: $stateOn,
            stateOff: $stateOff,
            payloadNotAvailable: $payloadNotAvailable,
            availabilityTemplate: $availabilityTemplate,
            availabilityTopic: $availabilityTopic,
            entityCategory: $entityCategory,
            optimistic: $optimistic,
            availabilityMode: $availabilityMode,
            uniqueId: $uniqueId,
            qos: $qos,
            retain: $retain,
            deviceClass: $deviceClass,
        );
    }
}
