<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Http\Resources\MQTT\DevScheduleGet;
use App\Jobs\ServiceEnd;
use App\Jobs\ServiceStart;
use App\Models\Device;
use App\Petkit\Devices\FreshElementSolo\UI as FreshElementSoloUI;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Livewire\Component;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class AppAnalysisBugfixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.enable.homeassistant' => false]);
    }

    private function device(string $type, array $attributes = []): Device
    {
        return Device::create([
            'serial_number' => 'BUGFIX0001',
            'device_type' => $type,
            'secret' => 'secret',
            'mqtt_subdomain' => 'localkit',
            'firmware' => '1.0.0',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'bt_mac' => 'aa:bb:cc:dd:ee:f0',
            'ap_mac' => 'aa:bb:cc:dd:ee:f1',
            'chip_id' => 'chip',
            'timezone' => 2,
            'locale' => 'Europe/Berlin',
            ...$attributes,
        ]);
    }

    private function storedConfiguration(Device $device): array
    {
        return json_decode(json_encode($device->definition()->resetConfiguration()), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_pura_max_stop_lightning_ends_the_light_service(): void
    {
        Bus::fake([ServiceStart::class, ServiceEnd::class]);

        $device = $this->device('t4');
        $device->definition()->stopLightning($device);

        Bus::assertDispatchedSync(ServiceEnd::class, function (ServiceEnd $job) {
            return (new ReflectionProperty(ServiceEnd::class, 'endAction'))->getValue($job) === 7;
        });
        Bus::assertNotDispatchedSync(ServiceStart::class);
    }

    public function test_fresh_element_solo_light_period_uses_light_range_end_to_end(): void
    {
        $device = $this->device('d4');
        $device->created_at = now();
        $configuration = $this->storedConfiguration($device);
        $configuration['settings']['lightRange'] = ['from' => 480, 'till' => 1200];
        $device->configuration = $configuration;
        $configuration = $device->configuration;

        $this->assertArrayNotHasKey('lightMultiRange', $configuration['settings']);

        $component = new class extends Component implements HasSchemas
        {
            use InteractsWithSchemas;

            public ?array $data = [];
        };
        $section = collect((new FreshElementSoloUI())->formFields())
            ->first(fn ($item) => method_exists($item, 'getHeading') && $item->getHeading() === 'Settings');
        $this->assertNotNull($section);

        $schema = Schema::make($component)->components([$section])->statePath('data');
        $schema->fill(['configuration' => $configuration]);
        $this->assertSame(
            ['from' => '08:00', 'till' => '20:00'],
            $component->data['configuration']['settings']['lightRange'] ?? null
        );

        $component->data['configuration']['settings']['lightRange'] = ['from' => '09:12', 'till' => '19:07'];
        $submission = $schema->getStateSnapshot();
        $this->assertSame(['from' => 552, 'till' => 1147], $submission['configuration']['settings']['lightRange'] ?? null);

        $merged = (new ReflectionMethod(EditDevice::class, 'fillUnsubmitted'))
            ->invoke(new EditDevice(), $submission['configuration'], $configuration);
        $device->configuration = $merged;

        $this->assertSame([552, 1147], $device->definition()->toDeviceInfo()['settings']['lightRange']);
    }

    public function test_purobot_ultra_multi_config_uses_saved_ranges(): void
    {
        $device = $this->device('t6');
        $configuration = $this->storedConfiguration($device);
        $configuration['settings']['lightMultiRange'] = ['name' => 'lightMultiRange', 'ranges' => [['from' => 60, 'till' => 120]]];
        $configuration['settings']['toneMultiRange'] = ['name' => 'toneMultiRange', 'ranges' => [['from' => 1320, 'till' => 300]]];
        $configuration['settings']['distrubMultiRange'] = ['name' => 'distrubMultiRange', 'ranges' => [['from' => 600, 'till' => 720]]];
        $configuration['settings']['cameraMultiRange'] = ['name' => 'cameraMultiRange', 'ranges' => [['from' => 30, 'till' => 180]]];
        $configuration['settings']['detectMultiRange'] = [[15, 45], [600, 660]];
        $device->configuration = $configuration;

        $response = $device->definition()->toDeviceMultiConfig();

        $this->assertSame(
            ['lightMultiRange' => [[60, 120]]],
            json_decode($response['lightMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['toneMultiRange' => [[1320, 300]]],
            json_decode($response['toneMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['distrubMultiRange' => [[600, 720]]],
            json_decode($response['distrubMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['cameraMultiRange' => [[
                'enable' => 1,
                'rpt' => '1,2,3,4,5,6,7',
                'time' => [[30, 180]],
            ]]],
            json_decode($response['cameraMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['detectMultiRange' => [[15, 45], [600, 660]]],
            json_decode($response['detectMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function test_purobot_crystal_multi_config_uses_saved_ranges(): void
    {
        $device = $this->device('t7');
        $configuration = $this->storedConfiguration($device);
        $configuration['settings']['lightMultiRange'] = ['name' => 'lightMultiRange', 'ranges' => [['from' => 90, 'till' => 150]]];
        $configuration['settings']['toneMultiRange'] = ['name' => 'toneMultiRange', 'ranges' => [['from' => 1260, 'till' => 360]]];
        $configuration['settings']['cameraMultiRange'] = ['name' => 'cameraMultiRange', 'ranges' => [['from' => 0, 'till' => 90]]];
        $configuration['settings']['detectMultiRange'] = [[10, 20]];
        $device->configuration = $configuration;

        $response = $device->definition()->toDeviceMultiConfig();

        $this->assertSame(
            ['lightMultiRange' => [[90, 150]]],
            json_decode($response['lightMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['toneMultiRange' => [[1260, 360]]],
            json_decode($response['toneMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );
        $this->assertSame(
            ['detectMultiRange' => [[10, 20]]],
            json_decode($response['detectMultiRange'], true, 512, JSON_THROW_ON_ERROR)
        );

        $expectedCamera = [[
            'enable' => 1,
            'rpt' => '1,2,3,4,5,6,7',
            'time' => [[0, 90]],
        ]];
        $this->assertSame(['cameraMultiNew' => $expectedCamera], json_decode($response['cameraMultiNew'], true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(['cameraMultiRange' => $expectedCamera], json_decode($response['cameraMultiRange'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_schedule_get_is_empty_instead_of_placeholder_times(): void
    {
        $device = $this->device('t4', ['petkit_id' => '400050372']);

        $this->call('POST', '/6/t4/dev_schedule_get', server: [
            'HTTP_X_DEVICE' => 'id=400050372&nonce=oFOcf5COHkji&timestamp=1789010012&type=T4&sign=7d232aba6105da70863db4ca5e3af301',
            'HTTP_USER_AGENT' => 'PETKIT DEV',
        ])
            ->assertOk()
            ->assertExactJson(['result' => []]);

        $payload = (new DevScheduleGet($device))->toArray(Request::create('/'));
        $this->assertSame([], $payload['payload']['schedule']);
    }

    public function test_pura_max_device_info_uses_configuration_ranges_and_flags(): void
    {
        $device = $this->device('t4');
        $configuration = $this->storedConfiguration($device);
        $configuration['settings']['disturbMultiRange'] = ['name' => 'disturbMultiRange', 'ranges' => [['from' => 60, 'till' => 600]]];
        $configuration['settings']['lightMultiRange'] = ['name' => 'lightMultiRange', 'ranges' => [['from' => 120, 'till' => 1320]]];
        $configuration['settings']['sandSaving'] = true;
        $configuration['settings']['fixedTimeRefresh'] = true;
        $device->configuration = $configuration;

        $settings = $device->definition()->toDeviceInfo()['settings'];

        $this->assertSame([60, 600], $settings['disturbRange']);
        $this->assertSame([120, 1320], $settings['lightRange']);
        $this->assertSame(1, $settings['sandSaving']);
        $this->assertSame(1, $settings['fixedTimeRefresh']);
        $this->assertArrayNotHasKey('disturbRage', $settings);
    }
}
