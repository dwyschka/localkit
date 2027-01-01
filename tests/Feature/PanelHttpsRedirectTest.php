<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The panel moves to https, the devices stay on plain http.
 */
class PanelHttpsRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['localkit.https.port' => 8081, 'localkit.https.redirect' => true]);
    }

    public function test_the_panel_is_sent_to_the_same_page_over_https(): void
    {
        $this->get('http://petkit.lan:8080/login?next=1')
            ->assertRedirect('https://petkit.lan:8081/login?next=1');
    }

    public function test_the_panel_over_https_is_served(): void
    {
        $this->get('https://petkit.lan:8081/login')->assertOk();
    }

    public function test_the_device_api_is_not_redirected(): void
    {
        $device = Device::create(['serial_number' => 'SN1', 'device_type' => 'd4', 'firmware' => '1.0.0', 'mac' => 'aa', 'bt_mac' => 'bb', 'ap_mac' => 'cc', 'chip_id' => 'chip', 'timezone' => 1, 'locale' => 'Europe/Berlin', 'secret' => 'secret', 'mqtt_subdomain' => 'localkit'])->refresh();
        $device->forceFill(['petkit_id' => '400050372'])->save();

        $this->call('POST', 'http://petkit.lan:8080/6/d4/dev_feed_get', server: [
            'HTTP_X_DEVICE' => 'id=400050372&nonce=n&timestamp=1&type=D4&sign=s',
        ])->assertOk();
    }

    public function test_device_routes_outside_the_api_are_not_redirected(): void
    {
        config(['localkit.storage.enabled' => true]);

        foreach (['/oci/n/localkit/b/localkit/o/d4h/1/missing.jpg', '/repository/missing.bin', '/up'] as $uri) {
            $this->assertFalse($this->get('http://petkit.lan:8080' . $uri)->isRedirect(), $uri);
        }
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['localkit.https.redirect' => false]);

        $this->get('http://petkit.lan:8080/login')->assertOk();
    }

    public function test_a_loopback_address_is_not_redirected(): void
    {
        $this->get('http://localhost:8080/login')->assertOk();
    }

    public function test_forwarded_https_without_a_trusted_proxy_is_ignored(): void
    {
        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://petkit.lan:8080/login')
            ->assertRedirect('https://petkit.lan:8081/login');
    }
}
