<?php

namespace Tests\Unit;

use App\Homeassistant\Select;
use App\Petkit\Devices\Concerns\DelayedCleaningOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Cross-device check on the Delayed Cleaning (`still_time`) entity.
 *
 * Three litter boxes expose the same firmware setting, and each used to carry
 * its own hand-copied option list: PuroMax 8 values, the T6 11, the T7 5, while
 * every Home Assistant entity advertised one shared but incomplete list of 8.
 * The 8 could not even represent 1200 s, the default of both Purobot models,
 * so Home Assistant had no state to show a freshly paired device in.
 *
 * DelayedCleaningOptions is now the single definition. This test asserts that
 * every device declaring $stillTime reads it from there, that no two of them
 * disagree, and that the list Home Assistant receives is the shared one.
 *
 * PurobotMax (T5) is the documented exception: its firmware offers its own
 * twelve stillTime values (0…3600 s in 60-180 s steps the other boxes do not
 * have, and no 1200/2400/3000), so it keeps its own list. Sharing one list
 * there would show the device intervals it does not accept, which is worse
 * than the duplication. It is listed here so the exception is a statement
 * rather than a silently skipped data set.
 */
class DelayedCleaningOptionsTest extends TestCase
{
    public static function deviceProvider(): array
    {
        $dir = dirname(__DIR__, 2) . '/app/Petkit/Devices';
        $out = [];

        foreach (glob($dir . '/*/Configuration.php') as $file) {
            $device = basename(dirname($file));
            $out[$device] = [$device, "App\\Petkit\\Devices\\$device\\Configuration"];
        }

        return $out;
    }

    /** The devices the setting belongs to; the others have no still_time entity. */
    private const LITTER_BOXES = ['PuraMax', 'PurobotCrystal', 'PurobotUltra'];

    /** The one litter box whose firmware accepts a different set; see the class docblock. */
    private const OWN_LIST = ['PurobotMax'];

    private const PUROBOTMAX_STILL_TIME = [
        '0', '30', '60', '120', '180', '240', '300', '600', '900', '1800', '2700', '3600',
    ];

    #[DataProvider('deviceProvider')]
    public function test_the_entity_reads_the_shared_definition(string $device, string $class): void
    {
        $r = new ReflectionClass($class);
        if (! $r->hasProperty('stillTime')) {
            $this->assertNotContains($device, self::LITTER_BOXES,
                "$device is a litter box but its Configuration has no \$stillTime");

            return;
        }

        $attributes = $r->getProperty('stillTime')->getAttributes(Select::class);

        if (in_array($device, self::OWN_LIST, true)) {
            $this->assertCount(1, $attributes, "$device needs exactly one Select on \$stillTime");
            $this->assertSame(self::PUROBOTMAX_STILL_TIME,
                array_values($attributes[0]->newInstance()->options),
                "$device's own still_time list changed; it is deliberately not the shared one");

            return;
        }

        $this->assertCount(1, $attributes, "$device needs exactly one Select on \$stillTime");

        $options = $attributes[0]->newInstance()->options;
        $this->assertIsArray($options, "$device's still_time entity has no options");

        foreach ($options as $option) {
            $this->assertIsString($option,
                "$device sends a non-string option; HA requires an array of strings");
        }

        $this->assertSame(DelayedCleaningOptions::VALUES, array_values($options),
            "$device's still_time options drifted from the shared definition");
    }

    public function test_the_three_litter_boxes_expose_the_same_options(): void
    {
        $lists = [];

        foreach (self::LITTER_BOXES as $device) {
            $class = "App\\Petkit\\Devices\\$device\\Configuration";
            $this->assertTrue(class_exists($class), "$device has no Configuration class");

            $r = new ReflectionClass($class);
            $attributes = $r->getProperty('stillTime')->getAttributes(Select::class);
            $this->assertCount(1, $attributes, "$device needs a Select on \$stillTime");

            $lists[$device] = array_values($attributes[0]->newInstance()->options);
        }

        $this->assertSame($lists['PuraMax'], $lists['PurobotCrystal'],
            'PuraMax and PurobotCrystal disagree on the still_time options');
        $this->assertSame($lists['PuraMax'], $lists['PurobotUltra'],
            'PuraMax and PurobotUltra disagree on the still_time options');
    }

    public function test_the_shared_list_is_the_superset_including_the_defaults(): void
    {
        $seconds = DelayedCleaningOptions::VALUES;

        // #89 widened the T6 dropdown; a merged feature is not reverted.
        foreach (['0', '30', '60', '300', '600', '900', '1200', '1800', '2400', '3000', '3600'] as $value) {
            $this->assertContains($value, $seconds, "the shared list is missing $value seconds");
        }

        $ints = array_map('intval', $seconds);
        $sorted = $ints;
        sort($sorted);
        $this->assertSame($sorted, $ints, 'the shared list has to be ascending');

        // Both Purobot defaults have to be selectable, or HA cannot show them.
        $this->assertContains('30', $seconds, 'PuraMax default (30) is not selectable');
        $this->assertContains('1200', $seconds, 'Purobot default (1200) is not selectable');
    }

    public function test_the_ui_labels_match_the_shared_seconds(): void
    {
        $options = DelayedCleaningOptions::options();

        $this->assertSame(
            array_map('strval', array_keys($options)),
            DelayedCleaningOptions::VALUES,
            'options() and VALUES disagree; the UI and the HA entity would offer different values'
        );

        $this->assertSame('60 Minutes', $options[3600],
            'all three boxes used to label 3600 differently - keep one spelling');
    }
}
