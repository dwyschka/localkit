<?php

namespace App\Petkit\Devices\Concerns;

use WendellAdriel\ValidatedDTO\Casting\IntegerCast;
use WendellAdriel\ValidatedDTO\Casting\StringCast;

/**
 * The validation, defaults and casts for the state/bookkeeping properties a
 * camera equipped device keeps next to its own settings.
 *
 * `ipAddress`, `lastUsedByPetId`, `lastUsedByName`, `workingState`, `error`
 * and `stream` appear as identical entries in `rules()`, `defaults()` and
 * `casts()` in all five camera devices. They are not firmware
 * settings: they are filled by Device::fromDevice() and the history
 * bookkeeping, and each entry is one line, so the three arrays had drifted
 * into three hand-copied lists of the same thing.
 *
 * A using class spreads these at the top of its own array:
 *
 *     return [
 *         ...$this->stateRules(),
 *         'schedule' => ['array'],
 *         ...
 *     ];
 *
 * Only for the devices whose property set is exactly this one. PuraMax and
 * the feeders keep their four-key lists inline: their `workingState` default
 * is `'IDLE'` rather than null, so sharing this would change behaviour.
 *
 * `ipAddress` is nullable and defaults to null: it is learned from the broker
 * (MQTT\Localkit) or typed into the panel, and absent until then.
 */
trait HasStateFragments
{
    /** @return array<string, array<int, string>> */
    protected function stateRules(): array
    {
        return [
            'ipAddress' => ['nullable', 'string'],
            'lastUsedByPetId' => ['nullable', 'integer'],
            'lastUsedByName' => ['nullable', 'string'],
            'workingState' => ['nullable', 'string'],
            'error' => ['nullable', 'string'],
            'stream' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, null|string> */
    protected function stateDefaults(): array
    {
        return [
            'ipAddress' => null,
            'lastUsedByPetId' => null,
            'lastUsedByName' => null,
            'workingState' => null,
            'error' => null,
            'stream' => null,
        ];
    }

    /** @return array<string, object> */
    protected function stateCasts(): array
    {
        return [
            'ipAddress' => new StringCast(),
            'lastUsedByPetId' => new IntegerCast(),
            'lastUsedByName' => new StringCast(),
            'workingState' => new StringCast(),
            'error' => new StringCast(),
            'stream' => new StringCast(),
        ];
    }
}
