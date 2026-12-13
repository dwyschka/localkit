<?php

namespace App\Homeassistant\Attributes;

use App\Homeassistant\HASwitch;
use Attribute;

/**
 * A `HASwitch` for a boolean device setting.
 *
 * Every switch in the device configurations is fed by `setting/set` and maps
 * true/false onto payload_on/payload_off and state_on/state_off, and all but
 * one of them is a config entity. Those five arguments were therefore
 * repeated at 114 of the 115 switch sites, five lines each, and a new setting
 * could be added with one of them subtly wrong.
 *
 * Only the defaults differ from HASwitch - the semantics are HASwitch's own,
 * which is why this is a subclass rather than a wrapper: BaseEntity::payload()
 * reads the properties directly, so discovery cannot tell the difference.
 *
 * Note for tests: `ReflectionProperty::getAttributes(HASwitch::class)` matches
 * the exact class only, so a `#[SettingSwitch]` is invisible to it. Use
 * `getAttributes(HASwitch::class, ReflectionAttribute::IS_INSTANCEOF)` when a
 * check has to cover both.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY)]
class SettingSwitch extends HASwitch
{
    public function __construct(
        public string $technicalName,
        public string $name,
        public string $commandTopic = 'setting/set',
        public string $icon = 'mdi:toggle-switch',
        public ?string $valueTemplate = null,
        public ?string $commandTemplate = null,
        public string|int|bool $payloadOn = true,
        public string|int|bool $payloadOff = false,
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
