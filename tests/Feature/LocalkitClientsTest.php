<?php

namespace Tests\Feature;

use App\Jobs\SetProperty;
use App\Models\Device;
use App\MQTT\Localkit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The broker publishes `localkit/clients` on every device connect/disconnect.
 * It is the only source of an IP address for the ESP32 devices, which never
 * report one in their state payload, and the online/offline source for every
 * device.
 */
class LocalkitClientsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Saving a device publishes its state to the Home Assistant broker.
        config(['app.enable.homeassistant' => false]);
    }

    private function puraMax(string $serialNumber = '20240413L12893'): Device
    {
        return Device::create([
            'serial_number' => $serialNumber,
            'device_type' => 't4',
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

    private function purobotMax(string $serialNumber = 'T50000000001'): Device
    {
        return Device::create([
            'serial_number' => $serialNumber,
            'device_type' => 't5',
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:01',
            'bt_mac' => 'aa:bb:cc:dd:ee:02',
            'ap_mac' => 'aa:bb:cc:dd:ee:03',
            'chip_id' => 'chip',
            'timezone' => 1,
            'locale' => 'Europe/London',
        ]);
    }

    public function test_an_object_payload_sets_connected_and_the_ip_address(): void
    {
        $device = $this->puraMax();

        Localkit::route('localkit/clients', [
            (object) ['id' => 'd_t4_20240413L12893|timestamp=1713000000', 'ip' => '10.10.46.57'],
        ]);

        $device->refresh();

        $this->assertTrue((bool) $device->mqtt_connected);
        $this->assertSame('10.10.46.57', $device->configuration['states']['ipAddress']);
        $this->assertSame('10.10.46.57', $device->configuration()->ipAddress);
    }

    public function test_an_ipv4_mapped_address_from_the_broker_is_normalised(): void
    {
        $device = $this->puraMax();

        Localkit::route('localkit/clients', [
            ['id' => 'd_t4_20240413L12893|timestamp=1713000000', 'ip' => '::ffff:192.168.1.20'],
        ]);

        $this->assertSame('192.168.1.20', $device->fresh()->configuration['states']['ipAddress']);
    }

    public function test_a_legacy_string_payload_still_marks_the_device_online_without_touching_the_ip(): void
    {
        $device = $this->puraMax();
        $configuration = $device->configuration;
        $configuration['states']['ipAddress'] = '192.168.1.99';
        $device->update(['configuration' => $configuration]);

        Localkit::route('localkit/clients', [
            'd_t4_20240413L12893|timestamp=1713000000',
        ]);

        $device->refresh();

        $this->assertTrue((bool) $device->mqtt_connected);
        $this->assertSame('192.168.1.99', $device->configuration['states']['ipAddress']);
    }

    public function test_a_device_missing_from_the_payload_goes_offline_but_keeps_its_ip(): void
    {
        $device = $this->puraMax();
        $device->update(['mqtt_connected' => true]);
        $configuration = $device->configuration;
        $configuration['states']['ipAddress'] = '10.10.46.57';
        $device->update(['configuration' => $configuration]);

        Localkit::route('localkit/clients', []);

        $device->refresh();

        $this->assertFalse((bool) $device->mqtt_connected);
        $this->assertSame('10.10.46.57', $device->configuration['states']['ipAddress']);
    }

    public function test_an_ip_only_change_never_pushes_settings_to_the_device(): void
    {
        $device = $this->puraMax();
        $device->update(['mqtt_connected' => true]);

        Bus::fake([SetProperty::class]);

        Localkit::route('localkit/clients', [
            (object) ['id' => 'd_t4_20240413L12893|timestamp=1713000000', 'ip' => '10.10.46.57'],
        ]);

        $this->assertSame('10.10.46.57', $device->fresh()->configuration['states']['ipAddress']);

        // PuraMax and Eversweet dispatch unconditionally, even with an empty
        // diff, so the job existing is not the signal - an empty `changes`
        // array is (SetProperty::handle() returns early on empty).
        foreach (Bus::dispatchedSync(SetProperty::class) as $job) {
            $property = new ReflectionProperty($job, 'changes');
            $this->assertSame([], $property->getValue($job),
                'an IP-only write must not queue any setting for the device');
        }
    }

    public function test_a_purobot_max_with_a_manual_ip_keeps_it(): void
    {
        $device = $this->purobotMax();
        $configuration = $device->configuration;
        $configuration['states']['ipAddress'] = '192.168.1.50';
        $configuration['states']['ipAddressOverride'] = true;
        $device->update(['configuration' => $configuration]);

        Localkit::route('localkit/clients', [
            (object) ['id' => 'd_t5_T50000000001|timestamp=1713000000', 'ip' => '10.10.46.57'],
        ]);

        $device->refresh();

        $this->assertTrue((bool) $device->mqtt_connected);
        $this->assertSame('192.168.1.50', $device->configuration['states']['ipAddress']);
        $this->assertTrue((bool) $device->configuration['states']['ipAddressOverride']);
    }

    public function test_a_purobot_max_without_the_override_learns_the_broker_ip(): void
    {
        $device = $this->purobotMax();

        Localkit::route('localkit/clients', [
            (object) ['id' => 'd_t5_T50000000001|timestamp=1713000000', 'ip' => '10.10.46.57'],
        ]);

        $this->assertSame('10.10.46.57', $device->fresh()->configuration['states']['ipAddress']);
    }

    public function test_an_unchanged_payload_writes_nothing(): void
    {
        $device = $this->puraMax();
        $payload = [
            (object) ['id' => 'd_t4_20240413L12893|timestamp=1713000000', 'ip' => '10.10.46.57'],
        ];

        Localkit::route('localkit/clients', $payload);
        $updatedAt = $device->fresh()->updated_at;

        $this->travel(1)->seconds();

        Localkit::route('localkit/clients', $payload);

        $this->assertSame(
            $updatedAt->toDateTimeString(),
            $device->fresh()->updated_at->toDateTimeString(),
            'a repeated, unchanged payload must not write to the device'
        );
    }
}
