<?php

namespace App\Petkit;

use App\Models\Device;
use App\Petkit\Devices\Configuration\ConfigurationInterface;
use App\Petkit\Devices\EversweetUltra\Configuration as EversweetUltraConfiguration;
use App\Petkit\Devices\EversweetUltra\Device as EversweetUltraDevice;
use App\Petkit\Devices\EversweetUltra\UI as EversweetUltraUI;
use App\Petkit\Devices\FreshElement3\Configuration as FreshElement3Configuration;
use App\Petkit\Devices\FreshElement3\Device as FreshElement3Device;
use App\Petkit\Devices\FreshElement3\UI as FreshElement3UI;
use App\Petkit\Devices\FreshElementSolo\Configuration as FreshElementSoloConfiguration;
use App\Petkit\Devices\FreshElementSolo\Device as FreshElementSoloDevice;
use App\Petkit\Devices\FreshElementSolo\UI as FreshElementSoloUI;
use App\Petkit\Devices\PuraMax\Configuration as PuraMaxConfiguration;
use App\Petkit\Devices\PuraMax\Device as PuraMaxDevice;
use App\Petkit\Devices\PuraMax\UI as PuraMaxUI;
use App\Petkit\Devices\PurobotCrystal\Configuration as PurobotCrystalConfiguration;
use App\Petkit\Devices\PurobotCrystal\Device as PurobotCrystalDevice;
use App\Petkit\Devices\PurobotCrystal\UI as PurobotCrystalUI;
use App\Petkit\Devices\PurobotMax\Configuration as PurobotMaxConfiguration;
use App\Petkit\Devices\PurobotMax\Device as PurobotMaxDevice;
use App\Petkit\Devices\PurobotMax\UI as PurobotMaxUI;
use App\Petkit\Devices\PurobotUltra\Configuration as PurobotUltraConfiguration;
use App\Petkit\Devices\PurobotUltra\Device as PurobotUltraDevice;
use App\Petkit\Devices\PurobotUltra\UI as PurobotUltraUI;
use App\Petkit\Devices\Unknown\Configuration as UnknownConfiguration;
use App\Petkit\Devices\Unknown\Device as UnknownDevice;
use App\Petkit\Devices\Unknown\UI as UnknownUI;
use App\Petkit\Devices\YumshareDual2\Configuration as YumshareDual2Configuration;
use App\Petkit\Devices\YumshareDual2\Device as YumshareDual2Device;
use App\Petkit\Devices\YumshareDual2\UI as YumshareDual2UI;
use App\Petkit\Devices\YumshareSolo\Configuration as YumshareSoloConfiguration;
use App\Petkit\Devices\YumshareSolo\Device as YumshareSoloDevice;
use App\Petkit\Devices\YumshareSolo\UI as YumshareSoloUI;
use App\Petkit\Devices\YumshareSolo2\Configuration as YumshareSolo2Configuration;
use App\Petkit\Devices\YumshareSolo2\Device as YumshareSolo2Device;
use App\Petkit\Devices\YumshareSolo2\UI as YumshareSolo2UI;
use Illuminate\Http\Request;

/**
 * Central registry of device implementations.
 *
 * A PetKit device is identified on the wire by its base type (`d4h`, `d4sh`,
 * ...) and, where the same firmware endpoint serves several hardware
 * generations, by its model code (`0` base model, `1` the AX620Q generation,
 * ...). This map is the single place where a (base type, model code) pair is
 * turned into a Device/Configuration/UI implementation, installer type and
 * sign-up version detection. Adding a new hardware generation means adding a
 * variant here and giving its Device class a static matchesSignup() method -
 * the signup controller itself stays device-agnostic.
 */
class DeviceRegistry
{
    /**
     * Base device type => model code => implementation.
     *
     * @var array<string, array<int, array{device: class-string, configuration: class-string, ui: class-string, installer: ?string}>>
     */
    private const DEFINITIONS = [
        't4' => [
            0 => [
                'device' => PuraMaxDevice::class,
                'configuration' => PuraMaxConfiguration::class,
                'ui' => PuraMaxUI::class,
                'installer' => null,
            ],
        ],
        'd3' => [
            0 => [
                'device' => FreshElement3Device::class,
                'configuration' => FreshElement3Configuration::class,
                'ui' => FreshElement3UI::class,
                'installer' => null,
            ],
        ],
        'd4' => [
            0 => [
                'device' => FreshElementSoloDevice::class,
                'configuration' => FreshElementSoloConfiguration::class,
                'ui' => FreshElementSoloUI::class,
                'installer' => null,
            ],
        ],
        'd4h' => [
            0 => [
                'device' => YumshareSoloDevice::class,
                'configuration' => YumshareSoloConfiguration::class,
                'ui' => YumshareSoloUI::class,
                'installer' => 'd4h',
            ],
            1 => [
                'device' => YumshareSolo2Device::class,
                'configuration' => YumshareSolo2Configuration::class,
                'ui' => YumshareSolo2UI::class,
                'installer' => 'd4h2',
            ],
        ],
        'd4sh' => [
            0 => [
                'device' => YumshareDual2Device::class,
                'configuration' => YumshareDual2Configuration::class,
                'ui' => YumshareDual2UI::class,
                'installer' => 'd4sh2',
            ],
        ],
        't7' => [
            0 => [
                'device' => PurobotCrystalDevice::class,
                'configuration' => PurobotCrystalConfiguration::class,
                'ui' => PurobotCrystalUI::class,
                'installer' => 't7',
            ],
        ],
        't6' => [
            0 => [
                'device' => PurobotUltraDevice::class,
                'configuration' => PurobotUltraConfiguration::class,
                'ui' => PurobotUltraUI::class,
                'installer' => 't6',
            ],
        ],
        't5' => [
            0 => [
                'device' => PurobotMaxDevice::class,
                'configuration' => PurobotMaxConfiguration::class,
                'ui' => PurobotMaxUI::class,
                'installer' => 't5',
            ],
        ],
        'w7h' => [
            0 => [
                'device' => EversweetUltraDevice::class,
                'configuration' => EversweetUltraConfiguration::class,
                'ui' => EversweetUltraUI::class,
                'installer' => 'w7h',
            ],
        ],
    ];

    /**
     * Versioned device type names that are accepted as aliases for a base type
     * plus model code, without storing the synthetic type on the device row.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    private const ALIASES = [
        'd4h2' => ['d4h', 1],
        'd4sh2' => ['d4sh', 0],
    ];

    /**
     * Work out which base type and model code a sign-up belongs to.
     *
     * Existing devices keep their stored generation, so a re-sign-up without
     * the original hardware hints cannot flip a gen2 device back to gen1.
     * Otherwise every variant with a detector gets a chance, newest generation
     * first; the unversioned default stays as the fallback.
     *
     * @return array{device_type: string, model_code: int}
     */
    public static function resolveSignup(string $deviceType, Request $request, ?Device $existing = null): array
    {
        if (isset(self::ALIASES[$deviceType])) {
            [$baseType, $modelCode] = self::ALIASES[$deviceType];

            return ['device_type' => $baseType, 'model_code' => $modelCode];
        }

        $variants = self::DEFINITIONS[$deviceType] ?? [];

        if ($variants === []) {
            return ['device_type' => $deviceType, 'model_code' => 0];
        }

        if ($existing !== null) {
            $existing = self::normaliseType((string) $existing->device_type, (int) ($existing->model_code ?? 0));

            // A stored non-default generation is authoritative: a later
            // re-signup may omit the hardware hints that identified it first.
            if ($existing['device_type'] === $deviceType && $existing['model_code'] !== 0) {
                return $existing;
            }
        }

        $signup = $request->all() + ['device_type' => $deviceType];
        $modelCodes = array_keys($variants);
        rsort($modelCodes);

        foreach ($modelCodes as $modelCode) {
            if ($modelCode === 0) {
                continue;
            }

            $class = $variants[$modelCode]['device'];

            if (is_callable([$class, 'matchesSignup']) && $class::matchesSignup($signup)) {
                return ['device_type' => $deviceType, 'model_code' => $modelCode];
            }
        }

        $default = isset($variants[0]) ? 0 : min($modelCodes);

        return ['device_type' => $deviceType, 'model_code' => $default];
    }

    public static function definition(Device $device): DeviceDefinition
    {
        $variant = self::variant($device);

        if ($variant === null) {
            return new UnknownDevice($device);
        }

        $class = $variant['device'];

        return new $class($device);
    }

    public static function configuration(Device $device): ConfigurationInterface
    {
        $variant = self::variant($device);

        if ($variant === null) {
            return UnknownConfiguration::fromDevice($device);
        }

        $class = $variant['configuration'];

        return $class::fromDevice($device);
    }

    public static function ui(Device $device): object
    {
        $variant = self::variant($device);

        if ($variant === null) {
            return new UnknownUI();
        }

        $class = $variant['ui'];

        return new $class($device);
    }

    public static function isSupported(Device $device): bool
    {
        return self::variant($device) !== null;
    }

    /** Installer type on the OTA repository, or null when there is none. */
    public static function installerType(Device $device): ?string
    {
        return self::variant($device)['installer'] ?? null;
    }

    /** The type used in MQTT device names and wire payloads (never an alias). */
    public static function wireType(Device $device): string
    {
        return self::normaliseType((string) $device->device_type, (int) ($device->model_code ?? 0))['device_type'];
    }

    /**
     * Base device types and the label of their default implementation, for
     * the panel's device-type select.
     *
     * @return array<string, string>
     */
    public static function typeNames(): array
    {
        $names = [];

        foreach (self::DEFINITIONS as $type => $variants) {
            $deviceClass = $variants[0]['device'];
            $names[$type] = $deviceClass::deviceName();
        }

        return $names;
    }

    /**
     * @return array{device: class-string, configuration: class-string, ui: class-string, installer: ?string}|null
     */
    private static function variant(Device $device): ?array
    {
        $resolved = self::normaliseType((string) $device->device_type, (int) ($device->model_code ?? 0));

        return self::DEFINITIONS[$resolved['device_type']][$resolved['model_code']] ?? null;
    }

    /**
     * @return array{device_type: string, model_code: int}
     */
    private static function normaliseType(string $deviceType, int $modelCode): array
    {
        if (isset(self::ALIASES[$deviceType])) {
            [$baseType, $aliasModel] = self::ALIASES[$deviceType];

            return [
                'device_type' => $baseType,
                'model_code' => $modelCode ?: $aliasModel,
            ];
        }

        return ['device_type' => $deviceType, 'model_code' => $modelCode];
    }
}
