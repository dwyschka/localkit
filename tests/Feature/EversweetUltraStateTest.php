<?php

namespace Tests\Feature;

use App\Jobs\SetProperty;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Replays messages captured from an Eversweet Ultra (W7H, firmware 409).
 */
class EversweetUltraStateTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;
    private array $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
        Bus::fake([SetProperty::class]);

        $this->fixtures = get_object_vars(json_decode(file_get_contents(base_path('tests/Fixtures/w7h_messages.json')), false, 512, JSON_THROW_ON_ERROR));

        $this->device = Device::create([
            'serial_number' => 'W7H0001', 'device_type' => 'w7h', 'secret' => 'secret',
            'mqtt_subdomain' => 'localkit', 'firmware' => '409', 'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0', 'ap_mac' => 'aa:bb:cc:dd:ee:f1', 'chip_id' => 'chip',
            'timezone' => 1, 'locale' => 'Europe/Zurich',
        ]);
    }

    private function receive(string $fixture): array
    {
        $entry = $this->fixtures[$fixture];
        $device = $this->device->fresh();
        $topic = sprintf('/sys/localkit/%s/thing/%s', $device->deviceName(), $entry->topic);
        $handlers = $device->definition()->stateTopics();
        $this->assertArrayHasKey($topic, $handlers);
        $definition = $device->definition();
        $definition->stateTopics()[$topic]($definition->getDevice(), $topic, $entry->message);

        return $this->device->fresh()->configuration['states'];
    }

    public function test_tank_levels_follow_the_device(): void
    {
        $this->assertSame(0, $this->receive('property_ok')['cwtState']);
        $this->assertSame(3, $this->receive('property_low')['cwtState']);
        $this->assertNull($this->device->fresh()->error);

        $states = $this->receive('property_empty');
        $this->assertSame(2, $states['cwtState']);
        $this->assertSame('water_tank_empty', $states['error']);

        $this->assertNull($this->receive('property_ok')['error']);
    }

    public function test_missing_parts_are_reported(): void
    {
        $this->assertSame('waste_tank_missing', $this->receive('err_tankDU')['error']);
        $states = $this->receive('err_taryD');
        $this->assertSame('tray_missing', $states['error']);
        $this->assertFalse($states['stgInstall']);
        $this->assertNull($this->receive('property_ok')['error']);
    }

    public function test_a_flush_is_dated_and_a_failure_keeps_the_last_success(): void
    {
        $end = json_decode($this->fixtures['flush_ok']->message->params->content)->event_end;

        $this->receive('work_start');
        $this->assertSame('WORKING', $this->device->fresh()->working_state);
        $states = $this->receive('flush_ok');
        $this->assertSame(['ok', $end], [$states['lastFlushResult'], $states['lastFlushAt']]);
        $this->assertSame('IDLE', $this->device->fresh()->working_state);

        // The device skips a flush while the clean tank is low.
        $states = $this->receive('flush_failed');
        $this->assertSame(['tankL', $end], [$states['lastFlushResult'], $states['lastFlushAt']]);
    }
}
