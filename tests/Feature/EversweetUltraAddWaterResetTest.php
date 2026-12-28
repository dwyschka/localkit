<?php

namespace Tests\Feature;

use App\Models\Device;
use App\MQTT\AddWaterResetMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EversweetUltraAddWaterResetTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);

        $this->device = Device::create([
            'serial_number' => 'W7H0001', 'device_type' => 'w7h', 'secret' => 'secret',
            'mqtt_subdomain' => 'localkit', 'firmware' => '409', 'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0', 'ap_mac' => 'aa:bb:cc:dd:ee:f1', 'chip_id' => 'chip',
            'timezone' => 1, 'locale' => 'Europe/Zurich',
        ]);
    }

    /** The firmware compares the name case-sensitively and ignores anything else. */
    public function test_it_uses_the_name_the_firmware_expects(): void
    {
        $answer = AddWaterResetMessage::send($this->device);
        $message = json_decode($answer->getMessage(), true);

        $this->assertStringEndsWith('/thing/service/add_water_Reset', $answer->getTopic());
        $this->assertSame('thing.service.add_water_Reset', $message['method']);
        $this->assertSame(['add_water_Reset' => 1], $message['params']);
    }

    /** The broker only passes a device the topics in its list. */
    public function test_the_broker_passes_it_on(): void
    {
        $this->assertContains(
            AddWaterResetMessage::send($this->device)->getTopic(),
            $this->device->definition()->subscribedTopics(),
        );
    }
}
