<?php

namespace Tests\Feature;

use App\Http\Resources\MQTT\DevServerInfo;
use App\Models\Device;
use App\Petkit\ProvisionServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Where a device is told to send its API calls.
 *
 * Three answers have to agree - the BLE wizard's default, `dev_serverinfo` over
 * HTTP and `dev_serverinfo` over MQTT - because a device provisioned over
 * Bluetooth is handed one and then polls for the other. They disagreed once
 * already and the device was moved off the server it had just signed up to, so
 * every case here checks the shared resolver and, where it can, both responses.
 *
 * The `/6/` suffix is part of the address, not decoration: the device appends
 * its paths to it verbatim and every route lives under that prefix.
 *
 * Plain PHPUnit assertions against the config, plus the two resources - no
 * browser and no broker involved.
 */
class ProvisionServerTest extends TestCase
{
    use RefreshDatabase;

    private function device(): Device
    {
        return Device::create([
            'serial_number' => 'PROVISION0001',
            'device_type' => 't6',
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

    /** The HTTP answer, which is what a device actually polls. */
    private function serverFromHttp(Device $device): string
    {
        $response = $this->post('/6/t6/dev_serverinfo', [], [
            'X-Device' => sprintf('id=%s&type=T6', $device->petkit_id),
        ]);

        $response->assertOk();

        return $response->json('result.apiServers.0');
    }

    /** The MQTT answer, built the same way UserGet::toDevServerInfo() does. */
    private function serverFromMqtt(Device $device): string
    {
        $payload = DevServerInfo::make($device)->resolve();

        return $payload['payload']['apiServers'][0];
    }

    public function test_the_default_is_petkits_own_european_api(): void
    {
        config(['petkit.local_ip' => null, 'petkit.provision_server' => null]);

        $this->assertSame('http://api-eu.petkt.com/6/', ProvisionServer::resolve());

        $device = $this->device();

        $this->assertSame('http://api-eu.petkt.com/6/', $this->serverFromHttp($device));
        $this->assertSame('http://api-eu.petkt.com/6/', $this->serverFromMqtt($device));
    }

    public function test_the_default_survives_sanitising(): void
    {
        // The wizard runs the field through sanitize() before it is kept; the
        // default must not be the thing that gets replaced by itself.
        $this->assertSame(ProvisionServer::DEFAULT, ProvisionServer::sanitize(ProvisionServer::DEFAULT));
        $this->assertSame(ProvisionServer::DEFAULT, ProvisionServer::sanitize('   '));
    }

    public function test_a_local_ip_wins_over_the_default(): void
    {
        config(['petkit.local_ip' => '192.168.1.10', 'petkit.provision_server' => null]);

        $this->assertSame('http://192.168.1.10/6/', ProvisionServer::resolve());

        $device = $this->device();

        $this->assertSame('http://192.168.1.10/6/', $this->serverFromHttp($device));
        $this->assertSame('http://192.168.1.10/6/', $this->serverFromMqtt($device));
    }

    public function test_a_whole_url_wins_over_the_local_ip(): void
    {
        config([
            'petkit.local_ip' => '192.168.1.10',
            'petkit.provision_server' => 'https://petkit.example.lan:8443/6/',
        ]);

        $this->assertSame('https://petkit.example.lan:8443/6/', ProvisionServer::resolve());
        $this->assertSame('https://petkit.example.lan:8443/6/', $this->serverFromHttp($this->device()));
    }

    public function test_a_local_ip_pasted_as_a_url_keeps_its_scheme(): void
    {
        config(['petkit.local_ip' => 'https://192.168.1.10/6/', 'petkit.provision_server' => null]);

        $this->assertSame('https://192.168.1.10/6/', ProvisionServer::resolve());
    }

    public function test_a_candidate_scheme_other_than_http_is_rejected(): void
    {
        $fallback = 'http://192.168.1.10/6/';

        $this->assertSame($fallback, ProvisionServer::sanitize('ftp://192.168.1.10/6/', $fallback));
        $this->assertSame($fallback, ProvisionServer::sanitize('not a url', $fallback));
        $this->assertSame($fallback, ProvisionServer::sanitize('', $fallback));
        $this->assertSame('https://api-eu.petkt.com/6/', ProvisionServer::sanitize('https://api-eu.petkt.com/6/', $fallback));
    }
}
