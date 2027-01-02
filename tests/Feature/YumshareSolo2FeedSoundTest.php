<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class YumshareSolo2FeedSoundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    public function test_device_info_reads_feed_sound_from_configuration(): void
    {
        $device = Device::create([
            'serial_number' => 'D4H2SOUND01',
            'device_type' => 'd4h',
            'model_code' => 1,
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'chip_id' => 'chip',
            'timezone' => 2,
            'locale' => 'Europe/Berlin',
        ]);

        $configuration = json_decode(json_encode($device->definition()->resetConfiguration()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('feedSound', $configuration['settings']);

        $configuration['settings']['feedSound'] = false;
        $device->configuration = $configuration;
        $this->assertSame(0, $device->definition()->toDeviceInfo()['settings']['feedSound']);

        $configuration['settings']['feedSound'] = true;
        $device->configuration = $configuration;
        $this->assertSame(1, $device->definition()->toDeviceInfo()['settings']['feedSound']);
    }
}
