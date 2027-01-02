<?php

namespace Tests\Unit;

use App\Homeassistant\BaseEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Guards the Concern extraction of the Home Assistant entity blocks.
 *
 * error, device_status, last_used_by, night, microphone, action_feed,
 * action_reset_desiccant and desiccant_durability were byte-identical copies in
 * up to eight Configuration classes. They now live in three traits. Two things
 * could go wrong silently, so both are asserted here:
 *
 * 1. A trait property must still be *discovered*. AutoDiscoveryService walks
 *    ReflectionClass::getProperties(); a trait property reports the using class
 *    as its declaring class, so it does - but that is a property of PHP worth a
 *    test, because if it ever changed, every device would quietly stop
 *    publishing those entities.
 * 2. The extraction must not have renamed, dropped or re-typed an entity. The
 *    expected payloads below are the ones that were on `beta` before the
 *    refactor; they are compared key by key, so an accidental "Camera" vs
 *    "Camera Switch" change fails here as it would in Home Assistant.
 *
 * Deliberately a plain PHPUnit TestCase: no database, no app boot.
 */
class SharedEntityConcernsTest extends TestCase
{
    /** The entity each trait is responsible for, per device. */
    private const EXPECTED = [
        'EversweetUltra' => [
            'error', 'device_status', 'last_used_by', 'night', 'microphone',
        ],
        'FreshElement3' => [
            'error', 'device_status', 'last_used_by',
            'action_feed', 'action_reset_desiccant', 'desiccant_durability',
        ],
        'FreshElementSolo' => [
            'error', 'device_status', 'last_used_by',
            'action_feed', 'action_reset_desiccant', 'desiccant_durability',
        ],
        'PuraMax' => ['error', 'device_status', 'last_used_by'],
        'PurobotCrystal' => [
            'error', 'device_status', 'last_used_by', 'night', 'microphone',
        ],
        'PurobotUltra' => [
            'error', 'device_status', 'last_used_by', 'night', 'microphone',
        ],
        'YumshareDual2' => [
            'error', 'device_status', 'last_used_by', 'night', 'microphone',
            'action_feed', 'action_reset_desiccant', 'desiccant_durability',
        ],
        'YumshareSolo' => [
            'error', 'device_status', 'last_used_by', 'night', 'microphone',
            'action_feed', 'action_reset_desiccant', 'desiccant_durability',
        ],
    ];

    /**
     * The attributes that moved, as they were published before the refactor.
     * Only the fields the traits set are listed; the rest come from BaseEntity.
     */
    private const PAYLOADS = [
        'error' => [
            'technicalName' => 'error',
            'name' => 'Error',
            'icon' => 'mdi:alert-circle',
            'entityCategory' => 'diagnostic',
        ],
        'device_status' => [
            'technicalName' => 'device_status',
            'name' => 'Device Status',
            'icon' => 'mdi:information-outline',
            'entityCategory' => 'diagnostic',
        ],
        'last_used_by' => [
            'technicalName' => 'last_used_by',
            'name' => 'Last Used By',
            'icon' => 'mdi:paw',
            'entityCategory' => 'diagnostic',
        ],
        'night' => [
            'technicalName' => 'night',
            'name' => 'Night Vision',
            'icon' => 'mdi:moon-new',
        ],
        'microphone' => [
            'technicalName' => 'microphone',
            'name' => 'Microphone',
            'icon' => 'mdi:microphone',
        ],
        'action_feed' => [
            'technicalName' => 'action_feed',
            'name' => 'Feed',
            'icon' => 'mdi:information-outline',
        ],
        'action_reset_desiccant' => [
            'technicalName' => 'action_reset_desiccant',
            'name' => 'Reset Desiccant',
            'icon' => 'mdi:diamond-stone',
        ],
        'desiccant_durability' => [
            'technicalName' => 'desiccant_durability',
            'name' => 'Desiccant Durability',
            'icon' => 'mdi:diamond-stone',
            'entityCategory' => 'config',
            'min' => 0,
            'max' => 90,
            'step' => 1,
        ],
    ];

    public static function deviceProvider(): array
    {
        return array_map(fn (string $device) => [$device], array_combine(
            array_keys(self::EXPECTED),
            array_keys(self::EXPECTED)
        ));
    }

    /** Every moved entity still exists, exactly once, with the same payload. */
    #[DataProvider('deviceProvider')]
    public function test_entities_survive_the_extraction_unchanged(string $device): void
    {
        $entities = $this->entitiesOf($device);

        foreach (self::EXPECTED[$device] as $technicalName) {
            $this->assertArrayHasKey($technicalName, $entities,
                "$device no longer publishes $technicalName");

            foreach (self::PAYLOADS[$technicalName] as $field => $expected) {
                $this->assertSame($expected, $entities[$technicalName][$field],
                    "$device's $technicalName.$field changed");
            }
        }
    }

    /**
     * The trait properties are read as the class's own, which is what both
     * AutoDiscoveryService and DeviceConfigurationIntegrityTest rely on.
     */
    public function test_trait_properties_report_the_using_class(): void
    {
        $class = 'App\\Petkit\\Devices\\PurobotUltra\\Configuration';
        $r = new ReflectionClass($class);

        foreach (['error', 'workingState', 'lastUsedByName', 'night', 'microphone'] as $property) {
            $this->assertTrue($r->hasProperty($property), "PurobotUltra lost \$$property");
            $this->assertSame($class, $r->getProperty($property)->getDeclaringClass()->getName(),
                "\$$property no longer reports $class as its declaring class");
        }
    }

    /** No entity is published twice, e.g. a leftover copy next to the trait. */
    public function test_no_entity_is_published_twice(): void
    {
        foreach (array_keys(self::EXPECTED) as $device) {
            $class = "App\\Petkit\\Devices\\$device\\Configuration";
            $r = new ReflectionClass($class);
            $seen = [];

            foreach ($r->getProperties() as $property) {
                foreach ($property->getAttributes() as $attribute) {
                    $instance = $attribute->newInstance();
                    if (! $instance instanceof BaseEntity) {
                        continue;
                    }

                    $this->assertArrayNotHasKey(
                        $instance->technicalName,
                        $seen,
                        "$device publishes {$instance->technicalName} twice "
                        ."({$seen[$instance->technicalName]} and {$property->getName()})"
                    );
                    $seen[$instance->technicalName] = $property->getName();
                }
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>> technical name => attribute fields
     */
    private function entitiesOf(string $device): array
    {
        $class = "App\\Petkit\\Devices\\$device\\Configuration";
        $r = new ReflectionClass($class);
        $out = [];

        foreach ($r->getProperties() as $property) {
            foreach ($property->getAttributes() as $attribute) {
                $instance = $attribute->newInstance();
                if (! $instance instanceof BaseEntity) {
                    continue;
                }

                $fields = [];
                foreach ((new ReflectionClass($instance))->getProperties() as $field) {
                    if ($field->getDeclaringClass()->getName() === BaseEntity::class) {
                        continue;
                    }
                    if (! $field->isInitialized($instance)) {
                        continue;
                    }
                    $fields[$field->getName()] = $field->getValue($instance);
                }

                $out[$instance->technicalName] = $fields;
            }
        }

        return $out;
    }
}
