<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevFeedGetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_plain_d4_gets_its_schedule_with_an_empty_post(): void
    {
        $device = Device::create(['serial_number' => 'SN1', 'device_type' => 'd4', 'firmware' => '1.0.0', 'mac' => 'aa', 'bt_mac' => 'bb', 'ap_mac' => 'cc', 'chip_id' => 'chip', 'timezone' => 1, 'locale' => 'Europe/Berlin', 'secret' => 'secret', 'mqtt_subdomain' => 'localkit'])->refresh();
        $device->forceFill(['petkit_id' => '400050372'])->save();

        // As captured from a D4: POST, no body, user agent "PETKIT DEV".
        $this->call('POST', '/6/d4/dev_feed_get', server: [
            'HTTP_X_DEVICE' => 'id=400050372&nonce=oFOcf5COHkji&timestamp=1789010012&type=D4&sign=7d232aba6105da70863db4ca5e3af301',
            'HTTP_USER_AGENT' => 'PETKIT DEV',
        ])
            ->assertOk()
            ->assertJsonStructure(['result' => ['nextTick', 'latest']]);
    }
}
