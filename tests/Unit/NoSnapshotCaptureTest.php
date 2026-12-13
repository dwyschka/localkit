<?php

namespace Tests\Unit;

use App\Homeassistant\BaseEntity;
use App\Petkit\Devices\PurobotUltra\Configuration as PurobotUltraConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * No device captures snapshots any more.
 *
 * `TakeSnapshot`, the `Snapshot` interface and the `last_snapshot` Image entity
 * were removed because the capture had no trigger left: `TAKE_SNAPSHOT` sat in
 * the `$actions` list of five devices, but no `DeviceActions::actions()` entry
 * was gated on it, so the panel had no button and the only caller was the
 * `action/start` `snapshot` payload. The entity could therefore never be
 * filled.
 *
 * This test makes a silent reintroduction visible on any device, not just the
 * T6. It is deliberately reflection-only - the Feature suite's app boot does
 * not come up outside the container.
 */
class NoSnapshotCaptureTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function deviceProvider(): array
    {
        $dir = dirname(__DIR__, 2).'/app/Petkit/Devices';
        $out = [];

        foreach (glob($dir.'/*/Configuration.php') as $file) {
            $device = basename(dirname($file));
            $out[$device] = [$device];
        }

        return $out;
    }

    #[DataProvider('deviceProvider')]
    public function test_no_device_publishes_an_image_entity(string $device): void
    {
        $class = "App\\Petkit\\Devices\\$device\\Configuration";

        if (! class_exists($class)) {
            $this->markTestSkipped("$device has no Configuration class");
        }

        $published = [];

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            foreach ($property->getAttributes() as $attribute) {
                $instance = $attribute->newInstance();

                if ($instance instanceof BaseEntity && (new ReflectionClass($instance))->getShortName() === 'Image') {
                    $published[] = $attribute->getArguments()['technicalName'] ?? $property->getName();
                }
            }
        }

        $this->assertSame([], $published, "$device still publishes a snapshot image entity");
    }

    #[DataProvider('deviceProvider')]
    public function test_no_device_implements_the_snapshot_interface(string $device): void
    {
        $deviceClass = "App\\Petkit\\Devices\\$device\\Device";

        if (! class_exists($deviceClass)) {
            $this->markTestSkipped("$device has no Device class");
        }

        $this->assertNotContains(
            'App\\Homeassistant\\Interfaces\\Snapshot',
            (new ReflectionClass($deviceClass))->getInterfaceNames(),
            "$device still implements Snapshot"
        );
    }

    #[DataProvider('deviceProvider')]
    public function test_no_device_offers_a_snapshot_action(string $device): void
    {
        $deviceClass = "App\\Petkit\\Devices\\$device\\Device";

        if (! class_exists($deviceClass)) {
            $this->markTestSkipped("$device has no Device class");
        }

        $reflection = new ReflectionClass($deviceClass);

        $this->assertNotContains(
            'take_snapshot',
            $reflection->getProperty('actions')->getDefaultValue(),
            "$device still lists the take_snapshot action"
        );

        $this->assertFalse(
            $reflection->hasMethod('takeSnapshot'),
            "$device still has a takeSnapshot() method"
        );
    }

    /**
     * The `lastSnapshot` property and its rule/default/cast stay, because
     * HasStateFragments declares them for every camera device and
     * fromDevice()/toArray() read `states.lastSnapshot`. Dropping the property
     * would break those arrays; publishing it is what has to stay gone.
     */
    public function test_the_camera_devices_keep_the_last_snapshot_bookkeeping(): void
    {
        $r = new ReflectionClass(PurobotUltraConfiguration::class);
        $instance = $r->newInstanceWithoutConstructor();

        $this->assertTrue($r->hasProperty('lastSnapshot'));

        foreach (['rules', 'defaults', 'casts'] as $method) {
            $this->assertArrayHasKey(
                'lastSnapshot',
                $r->getMethod($method)->invoke($instance),
                "state $method() lost the lastSnapshot entry"
            );
        }
    }
}
