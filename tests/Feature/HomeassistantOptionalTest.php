<?php

namespace Tests\Feature;

use App\Events\DeviceActivity;
use App\Events\DeviceUpdated;
use App\Homeassistant\Publisher;
use App\Integrations\Integration;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Home Assistant is optional: a disabled, unconfigured or unreachable broker
 * must never break device handling or model saves.
 */
class HomeassistantOptionalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    private function device(): Device
    {
        return Device::create([
            'serial_number' => 'HA000000001',
            'device_type' => 'd4',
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
    }

    private function enableWithUnreachableBroker(): void
    {
        config([
            'app.enable.homeassistant' => true,
            'mqtt-client.connections.homeassistant.host' => '127.0.0.1',
            // Nothing listens here, so the connect is refused immediately.
            'mqtt-client.connections.homeassistant.port' => 1,
        ]);
    }

    public function test_it_is_disabled_without_a_broker_host(): void
    {
        config([
            'app.enable.homeassistant' => true,
            'mqtt-client.connections.homeassistant.host' => null,
        ]);

        $this->assertFalse(Publisher::enabled());
    }

    public function test_an_unreachable_broker_does_not_break_saving_a_device(): void
    {
        $device = $this->device();
        $this->enableWithUnreachableBroker();
        Log::spy();

        $device->update(['name' => 'Feeder']);

        $this->assertSame('Feeder', $device->fresh()->name);
        Log::shouldHaveReceived('error')->with('[Integration] Handling an event failed', \Mockery::any())->once();
    }

    public function test_an_unreachable_broker_does_not_break_publishing_an_event(): void
    {
        $device = $this->device();
        $this->enableWithUnreachableBroker();
        Log::spy();

        DeviceActivity::dispatch($device, 'detect');

        Log::shouldHaveReceived('error')->with('[Integration] Handling an event failed', \Mockery::any())->once();
    }

    public function test_a_failing_integration_does_not_stop_the_others(): void
    {
        $failing = new class implements Integration {
            public function enabled(): bool { return true; }
            public function deviceUpdated(DeviceUpdated $event): void { throw new \RuntimeException('down'); }
            public function deviceActivity(DeviceActivity $event): void { throw new \RuntimeException('down'); }
        };
        $recording = new class implements Integration {
            public array $received = [];
            public function enabled(): bool { return true; }
            public function deviceUpdated(DeviceUpdated $event): void { $this->received[] = 'updated'; }
            public function deviceActivity(DeviceActivity $event): void { $this->received[] = $event->type; }
        };
        $this->app->instance('test.failing', $failing);
        $this->app->instance('test.recording', $recording);
        config(['localkit.integrations' => ['test.failing', 'test.recording']]);

        $device = $this->device();
        $device->update(['name' => 'Feeder']);
        DeviceActivity::dispatch($device, 'detect');

        $this->assertSame(['updated', 'detect'], $recording->received);
    }
}
