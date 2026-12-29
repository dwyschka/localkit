<?php

namespace Tests\Feature;

use App\Models\Device;
use Tests\TestCase;

class YumshareDualMultiRangeTest extends TestCase
{
    public function test_multi_config_returns_saved_ranges(): void
    {
        $device = new Device();
        $device->device_type = 'd4sh';
        $configuration = $device->definition()->resetConfiguration();
        $ranges = [
            'toneMultiRange' => [[0, 470]],
            'lightMultiRange' => [[480, 1200]],
            'detectMultiRange' => [[60, 120], [600, 720]],
        ];
        foreach ($ranges as $key => $value) {
            $configuration['settings'][$key] = $value;
        }
        $device->configuration = $configuration;
        $response = $device->definition()->toDeviceMultiConfig();
        foreach ($ranges as $key => $value) {
            $this->assertSame([$key => $value], json_decode($response[$key], true, 512, JSON_THROW_ON_ERROR));
        }
        $this->assertSame(['cameraMultiNew' => [['enable' => 1, 'rpt' => '1,2,3,4,5,6,7', 'time' => [[0, 1440]]]]], json_decode($response['cameraMultiNew'], true, 512, JSON_THROW_ON_ERROR));
    }
}
