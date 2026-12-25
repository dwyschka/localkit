<?php

namespace Tests\Feature;

use App\Jobs\SetProperty;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A device has no stored configuration until its first update, so there is
 * nothing to compare that update with.
 */
class DeviceFirstSignupTest extends TestCase
{
    use RefreshDatabase;

    public static function deviceTypes(): array
    {
        return array_map(fn (string $type) => [$type], ['t4', 'd3', 'd4', 'd4h', 'd4sh', 't7', 't6', 't5', 'w7h']);
    }

    #[DataProvider('deviceTypes')]
    public function test_filling_in_the_defaults_neither_fails_nor_pushes_them(string $type): void
    {
        Bus::fake([SetProperty::class]);
        Log::spy();

        $device = $this->newDevice($type);
        $device->update(['firmware' => '1.0.1']);

        $this->assertNotNull($device->fresh()->configuration);
        Log::shouldNotHaveReceived('error');
        $this->assertSame([], $this->pushed());
    }

    #[DataProvider('deviceTypes')]
    public function test_a_setting_changed_in_the_first_update_is_pushed(string $type): void
    {
        Bus::fake([SetProperty::class]);

        $device = $this->newDevice($type);
        $configuration = $device->definition()->resetConfiguration();
        $key = array_key_first(array_filter($configuration['settings'], is_bool(...)));
        $this->assertNotNull($key);
        $configuration['settings'][$key] = ! $configuration['settings'][$key];

        $device->update(['configuration' => $configuration]);

        $this->assertSame([$key => (int) $configuration['settings'][$key]], $this->pushed());
    }

    private function newDevice(string $type): Device
    {
        return Device::create(['serial_number' => 'SN1', 'device_type' => $type, 'firmware' => '1.0.0', 'mac' => 'aa', 'bt_mac' => 'bb', 'ap_mac' => 'cc', 'chip_id' => 'chip', 'timezone' => 1, 'locale' => 'Europe/Berlin', 'secret' => 'secret', 'mqtt_subdomain' => 'localkit'])->refresh();
    }

    /** Everything sent to the device, merged. */
    private function pushed(): array
    {
        $changes = new ReflectionProperty(SetProperty::class, 'changes');

        return Bus::dispatchedSync(SetProperty::class)
            ->reduce(fn (array $all, SetProperty $job) => [...$all, ...$changes->getValue($job)], []);
    }
}
