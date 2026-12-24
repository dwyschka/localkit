<?php

namespace Tests\Unit;

use App\Homeassistant\Select;
use App\Petkit\Devices\Concerns\CleaningIntervalOptions;
use App\Petkit\Devices\Concerns\DelayedCleaningOptions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Cross-device check on the "Time Interval Of Each Cleaning" (`auto_interval_min`)
 * select, and on the boundary to Delayed Cleaning (`still_time`).
 *
 * The 8 values were hand-copied into PuraMax, the T6 and the T7, and once more
 * into PuraMax's `stopTime`. CleaningIntervalOptions now owns the list. This
 * test asserts the three entities still agree and read from it, so a future
 * edit to one device cannot silently widen the dropdown on that device only.
 *
 * The second test is the important one: the two settings are *not* the same
 * list. #89 widened DelayedCleaningOptions to include 1200 s, and merging the
 * two constants would offer the device intervals it does not accept - or, the
 * other way round, take 1200 s away from HA's still_time entity.
 */
class CleaningIntervalOptionsTest extends TestCase
{
    /** Devices with an auto_interval_min entity. */
    private const DEVICES = ['PuraMax', 'PurobotCrystal', 'PurobotUltra'];

    public function test_the_three_entities_agree_and_read_the_shared_list(): void
    {
        $lists = [];

        foreach (self::DEVICES as $device) {
            $class = "App\\Petkit\\Devices\\$device\\Configuration";
            $this->assertTrue(class_exists($class), "$device has no Configuration class");

            $r = new ReflectionClass($class);
            $this->assertTrue($r->hasProperty('autoIntervalMin'),
                "$device has no \$autoIntervalMin");

            $attributes = $r->getProperty('autoIntervalMin')->getAttributes(Select::class);
            $this->assertCount(1, $attributes, "$device needs exactly one Select on \$autoIntervalMin");

            $options = $attributes[0]->newInstance()->options;
            $this->assertIsArray($options, "$device's auto_interval_min has no options");

            foreach ($options as $option) {
                $this->assertIsString($option,
                    "$device sends a non-string option; HA requires an array of strings");
            }

            $this->assertSame(CleaningIntervalOptions::VALUES, array_values($options),
                "$device's auto_interval_min drifted from the shared list");

            $lists[$device] = array_values($options);
        }

        $this->assertSame($lists['PuraMax'], $lists['PurobotCrystal'],
            'PuraMax and PurobotCrystal disagree on the auto_interval_min options');
        $this->assertSame($lists['PuraMax'], $lists['PurobotUltra'],
            'PuraMax and PurobotUltra disagree on the auto_interval_min options');
    }

    public function test_the_list_stays_distinct_from_delayed_cleaning(): void
    {
        $this->assertNotSame(CleaningIntervalOptions::VALUES, DelayedCleaningOptions::VALUES,
            'the two settings have different accepted values; one constant for both would '
            .'offer a device intervals it rejects');

        // #89 added these to still_time only.
        foreach (['1200', '2400', '3000'] as $onlyDelayed) {
            $this->assertNotContains($onlyDelayed, CleaningIntervalOptions::VALUES,
                "$onlyDelayed s belongs to Delayed Cleaning, not to auto_interval_min");
        }

        $ints = array_map('intval', CleaningIntervalOptions::VALUES);
        $sorted = $ints;
        sort($sorted);
        $this->assertSame($sorted, $ints, 'the shared list has to be ascending');
    }

    public function test_puramax_stop_time_uses_the_same_value_set(): void
    {
        $class = 'App\\Petkit\\Devices\\PuraMax\\Configuration';
        $r = new ReflectionClass($class);

        $attributes = $r->getProperty('stopTime')->getAttributes(Select::class);
        $this->assertCount(1, $attributes, 'PuraMax needs exactly one Select on $stopTime');

        $this->assertSame(CleaningIntervalOptions::VALUES,
            array_values($attributes[0]->newInstance()->options),
            'stopTime and auto_interval_min accept the same values on the firmware; they must not drift');
    }
}
