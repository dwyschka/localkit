<?php

namespace Tests\Feature;

use App\Filament\Resources\DeviceResource\Pages\EditDevice;
use App\Models\Device;
use App\Petkit\Devices\YumshareDual2\UI;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use ReflectionMethod;
use Tests\TestCase;

class YumshareDualRefillAlarmTest extends TestCase
{
    public function test_alarm_range_loads_and_submits_in_device_settings(): void
    {
        $device = new Device();
        $device->device_type = 'd4sh';
        $device->created_at = now();
        $configuration = $device->definition()->resetConfiguration();
        $configuration['settings']['foodWarn'] = false;
        $configuration['settings']['foodWarnRange'] = ['from' => 480, 'till' => 1200];
        $device->configuration = $configuration;
        $configuration = $device->configuration;

        $component = new class extends Component implements HasSchemas {
            use InteractsWithSchemas;

            public ?array $data = [];
        };
        $section = collect((new UI())->formFields())->first(fn ($item) => method_exists($item, 'getHeading') && $item->getHeading() === 'Settings');
        $this->assertNotNull($section);
        $schema = Schema::make($component)->components([$section])->statePath('data');
        $schema->fill(['configuration' => $configuration]);
        $this->assertSame(['from' => '08:00', 'till' => '20:00'], $component->data['configuration']['settings']['foodWarnRange'] ?? null);
        $component->data['configuration']['settings']['foodWarnRange'] = ['from' => '09:12', 'till' => '19:07'];
        $submission = $schema->getStateSnapshot();
        $this->assertSame(['from' => 552, 'till' => 1147], $submission['configuration']['settings']['foodWarnRange'] ?? null);
        $this->assertArrayNotHasKey('from', $submission);
        $this->assertArrayNotHasKey('till', $submission);
        $merged = (new ReflectionMethod(EditDevice::class, 'fillUnsubmitted'))->invoke(new EditDevice(), $submission['configuration'], $configuration);
        $device->configuration = $merged;
        $settings = $device->definition()->toDeviceInfo()['settings'];
        $this->assertSame(['from' => 552, 'till' => 1147], $settings['foodWarnRange']);
        $this->assertSame(0, $settings['foodWarn']);
    }
}
