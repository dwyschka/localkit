<?php

namespace Tests\Feature;

use App\Homeassistant\HomeassistantTopicService;
use App\Jobs\SetProperty;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * localkit:homeassistant loads the devices once and then waits for commands,
 * while localkit:listen keeps writing what the devices report. A command must
 * build on what is stored now, not on the copy from when the process started.
 */
class HomeassistantCommandFreshDeviceTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_command_keeps_what_changed_since_the_process_started(): void
    {
        config(['app.enable.homeassistant' => false]);
        Bus::fake([SetProperty::class]);

        $device = Device::create([
            'serial_number' => 'W7H0001', 'device_type' => 'w7h', 'secret' => 'secret',
            'mqtt_subdomain' => 'localkit', 'firmware' => '409', 'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0', 'ap_mac' => 'aa:bb:cc:dd:ee:f1', 'chip_id' => 'chip',
            'timezone' => 1, 'locale' => 'Europe/Zurich',
        ]);
        $device->update(['configuration' => $device->definition()->configuration()]);

        $service = new HomeassistantTopicService(Device::all());

        // Meanwhile the device reports, and a setting is changed in the panel.
        $reported = $device->fresh();
        $configuration = $reported->configuration;
        $configuration['states']['cwtInstall'] = true;
        $configuration['settings']['volume'] = 3;
        $reported->update(['configuration' => $configuration]);

        $topic = sprintf('localkit/%s/%s/setting/set', $device->productKey(), $device->deviceName());
        $service->resolve($topic, (object) ['flushCycle' => 24]);

        $configuration = $device->fresh()->configuration;
        $this->assertSame(24, $configuration['settings']['flushCycle']);
        $this->assertSame(3, $configuration['settings']['volume']);
        $this->assertTrue($configuration['states']['cwtInstall']);
    }
}
