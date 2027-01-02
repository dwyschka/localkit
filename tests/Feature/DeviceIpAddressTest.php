<?php

namespace Tests\Feature;

use App\Console\Commands\LocalkitListen;
use App\Models\Device;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

/**
 * Every Configuration carries an `ipAddress`, because not every device
 * reports one: the ESP32 models never do, and the broker's source address is
 * their only source. The value is nullable, so it exists before it is learned.
 */
class DeviceIpAddressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    /** @return array<string, array{string}> */
    public static function deviceProvider(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2).'/app/Petkit/Devices/*/Configuration.php') as $file) {
            $device = basename(dirname($file));
            $out[$device] = [$device];
        }

        return $out;
    }

    private function device(string $type, string $serialNumber = 'IP000000001', int $modelCode = 0): Device
    {
        return Device::create([
            'serial_number' => $serialNumber,
            'device_type' => $type,
            'model_code' => $modelCode,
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

    #[DataProvider('deviceProvider')]
    public function test_a_configuration_reads_and_writes_the_ip_address(string $device): void
    {
        $typeCode = match ($device) {
            'PuraMax' => 't4',
            'FreshElement3' => 'd3',
            'FreshElementSolo' => 'd4',
            'YumshareSolo' => 'd4h',
            'YumshareSolo2' => 'd4h',
            'YumshareDual2' => 'd4sh',
            'PurobotCrystal' => 't7',
            'PurobotUltra' => 't6',
            'PurobotMax' => 't5',
            'EversweetUltra' => 'w7h',
            'Unknown' => 't9',
        };

        $model = $this->device($typeCode, modelCode: $device === 'YumshareSolo2' ? 1 : 0);
        $configuration = $model->configuration;
        $configuration['states']['ipAddress'] = '192.168.1.33';
        $model->update(['configuration' => $configuration]);

        $model->refresh();

        $this->assertSame('192.168.1.33', $model->configuration()->ipAddress,
            "$device does not read ipAddress from the stored configuration");
        $this->assertSame('192.168.1.33', $model->configuration()->toArray()['states']['ipAddress'],
            "$device does not publish ipAddress under states");
    }

    public function test_the_ip_address_is_null_until_it_is_known(): void
    {
        $model = $this->device('d3');

        $this->assertNull($model->configuration()->ipAddress);
        $this->assertNull($model->configuration()->toArray()['states']['ipAddress']);
    }

    public function test_a_camera_stream_url_is_null_without_an_ip(): void
    {
        $model = $this->device('d4h');

        $this->assertNull($model->configuration()->toArray()['states']['stream']);
    }

    /**
     * The address comes from the broker alone. A state report used to have it
     * parsed out of `other`, and one without it emptied the stored address.
     */
    public function test_a_state_report_leaves_the_ip_address_alone(): void
    {
        $device = $this->device('d4h');
        $configuration = $device->definition()->configuration();
        $configuration['states']['ipAddress'] = '10.0.0.7';
        $device->update(['configuration' => $configuration]);

        $listener = new LocalkitListen;
        $listener->setLaravel($this->app);
        $listener->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));
        $topic = sprintf('/sys/%s/%s/thing/event/feed_stop/post', $device->productKey(), $device->deviceName());

        foreach (['Wifi:"home"', 'Ip:"10.0.0.99",Wifi:"home"'] as $other) {
            $state = json_encode(['ir' => 1, 'bowl' => 1, 'door' => 1, 'food' => 1, 'other' => $other]);
            $listener->handleMessage($topic, json_encode(['id' => '1', 'params' => ['state' => $state]]));

            $this->assertSame('10.0.0.7', $device->fresh()->configuration['states']['ipAddress'], $other);
        }
    }
}
