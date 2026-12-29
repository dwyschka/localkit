<?php

namespace Tests\Feature;

use App\Jobs\SetProperty;
use App\Models\Device;
use App\MQTT\PropertySetMessage;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

class SurplusPropertyChangeTest extends TestCase
{
    public static function transitions(): array
    {
        $cases = [];
        foreach (['d4sh', 'd4h'] as $type) {
            foreach ([
                'off-low' => [0, 1, 1, 1, 30, 1],
                'low-moderate' => [1, 1, 1, 2, 60, 2],
                'moderate-full' => [1, 2, 1, 3, 80, 3],
                'full-off' => [1, 3, 0, 3, 0, 3],
                'level-while-off' => [0, 3, 0, 2, 0, 2],
            ] as $name => $values) {
                $cases[$type.'-'.$name] = [$type, ...$values];
            }
        }

        return $cases;
    }

    #[DataProvider('transitions')]
    public function test_property_update_sends_wire_threshold_and_level(
        string $type, int $oldEnabled, int $oldLevel, int $enabled, int $level,
        int $threshold, int $wireLevel
    ): void {
        Bus::fake([SetProperty::class]);
        $device = new Device();
        $device->forceFill(['device_type' => $type, 'serial_number' => 'TEST', 'mqtt_subdomain' => 'test']);
        $configuration = $device->definition()->resetConfiguration();
        $configuration['settings']['surplusControl'] = $oldEnabled;
        $configuration['settings']['surplusStandard'] = $oldLevel;
        $device->configuration = $configuration;
        $device->syncOriginal();
        $configuration['settings']['surplusControl'] = $enabled;
        $configuration['settings']['surplusStandard'] = $level;
        $device->configuration = $configuration;
        $device->definition()->propertyChange($device);

        Bus::assertDispatchedSync(SetProperty::class, function (SetProperty $job) use ($device, $threshold, $wireLevel) {
            $changes = (new ReflectionProperty(SetProperty::class, 'changes'))->getValue($job);
            $payload = json_decode(PropertySetMessage::send($device, $changes)->getMessage(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($threshold, $payload['params']['surplusControl'] ?? null);
            $this->assertSame($wireLevel, $payload['params']['surplusStandard'] ?? null);

            return true;
        });
    }
}
