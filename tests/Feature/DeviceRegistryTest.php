<?php

namespace Tests\Feature;

use App\Localkit\CameraInstaller;
use App\Models\Device;
use App\Petkit\DeviceRegistry;
use App\Petkit\Devices\Unknown\Device as UnknownDevice;
use App\Petkit\Devices\YumshareDual2\Device as YumshareDual2Device;
use App\Petkit\Devices\YumshareSolo\Device as YumshareSoloDevice;
use App\Petkit\Devices\YumshareSolo2\Device as YumshareSolo2Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class DeviceRegistryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    private function device(string $type, int $modelCode = 0): Device
    {
        $device = new Device();
        $device->forceFill([
            'serial_number' => 'REGISTRY0001',
            'device_type' => $type,
            'model_code' => $modelCode,
            'petkit_id' => 123,
            'mqtt_subdomain' => 'localkit',
        ]);

        return $device;
    }

    public function test_d4h_signup_resolves_gen1_and_gen2_variants(): void
    {
        $gen1 = DeviceRegistry::resolveSignup('d4h', Request::create('/6/d4h/dev_signup', 'GET', [
            'hardware' => 1,
        ]));
        $this->assertSame(['device_type' => 'd4h', 'model_code' => 0], $gen1);

        $gen2ChipId = DeviceRegistry::resolveSignup('d4h', Request::create('/6/d4h/dev_signup', 'GET', [
            'chipId' => '6018760',
            'hardware' => 1,
        ]));
        $this->assertSame(['device_type' => 'd4h', 'model_code' => 1], $gen2ChipId);

        $gen2Hardware = DeviceRegistry::resolveSignup('d4h', Request::create('/6/d4h/dev_signup', 'GET', [
            'hardware' => 2,
        ]));
        $this->assertSame(['device_type' => 'd4h', 'model_code' => 1], $gen2Hardware);
    }

    public function test_existing_gen2_keeps_its_model_code_when_signup_omits_hints(): void
    {
        $existing = $this->device('d4h', 1);

        $resolved = DeviceRegistry::resolveSignup('d4h', Request::create('/6/d4h/dev_signup', 'GET', [
            'hardware' => 1,
        ]), $existing);

        $this->assertSame(['device_type' => 'd4h', 'model_code' => 1], $resolved);
    }

    public function test_registry_maps_variants_to_implementations_and_installers(): void
    {
        $solo1 = $this->device('d4h', 0);
        $this->assertInstanceOf(YumshareSoloDevice::class, $solo1->definition());
        $this->assertSame('d4h', CameraInstaller::type($solo1));
        $this->assertSame('d_d4h_REGISTRY0001', $solo1->deviceName());

        $solo2 = $this->device('d4h', 1);
        $this->assertInstanceOf(YumshareSolo2Device::class, $solo2->definition());
        $this->assertSame('d4h2', CameraInstaller::type($solo2));
        $this->assertSame('d_d4h_REGISTRY0001', $solo2->deviceName());

        $dual2 = $this->device('d4sh', 0);
        $this->assertInstanceOf(YumshareDual2Device::class, $dual2->definition());
        $this->assertSame('Petkit YumShare Dual 2', YumshareDual2Device::deviceName());
        $this->assertSame('d4sh2', CameraInstaller::type($dual2));
        $this->assertSame('d_d4sh_REGISTRY0001', $dual2->deviceName());
    }

    public function test_unknown_model_version_falls_back_to_unknown_device(): void
    {
        $future = $this->device('d4h', 2);

        $this->assertInstanceOf(UnknownDevice::class, $future->definition());
        $this->assertFalse($future->isSupported());
        $this->assertNull(CameraInstaller::type($future));
    }

    public function test_signup_endpoint_stores_gen2_model_code_without_controller_special_cases(): void
    {
        $this->post('/6/d4h/dev_signup', [
            'sn' => 'D4H2REG0001',
            'chipId' => '6018760',
            'hardware' => 1,
            'firmware' => '810',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'locale' => 'Europe/Berlin',
            'timezone' => '2.0',
        ])->assertOk();

        $device = Device::whereSerialNumber('D4H2REG0001')->firstOrFail();
        $this->assertSame('d4h', $device->device_type);
        $this->assertSame(1, $device->model_code);
        $this->assertInstanceOf(YumshareSolo2Device::class, $device->definition());
    }
}
