<?php

namespace Tests\Unit;

use App\MQTT\Localkit;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The `localkit/clients` payload changed shape when the broker started
 * publishing source addresses, but broker and app are deployed separately, so
 * both shapes are live at once: bare client id strings and {id, ip} objects.
 *
 * Deliberately a plain PHPUnit TestCase: parseClients() is pure.
 */
class LocalkitClientsTest extends TestCase
{
    private const DEVICE_ID = 'd_t4_20240413L12893|timestamp=1713000000';

    public function test_a_legacy_string_client_id_is_parsed(): void
    {
        $this->assertSame(
            [['serialNumber' => '20240413L12893', 'ip' => null]],
            Localkit::parseClients([self::DEVICE_ID])
        );
    }

    public function test_an_object_element_with_an_ip_is_parsed(): void
    {
        $this->assertSame(
            [['serialNumber' => '20240413L10111', 'ip' => '10.10.46.57']],
            Localkit::parseClients([
                (object) ['id' => 'd_t4_20240413L10111|timestamp=1', 'ip' => '10.10.46.57'],
            ])
        );
    }

    public function test_a_null_ip_stays_null(): void
    {
        $this->assertSame(
            [['serialNumber' => '20240413L10111', 'ip' => null]],
            Localkit::parseClients([['id' => 'd_t4_20240413L10111|timestamp=1', 'ip' => null]])
        );
    }

    public function test_a_missing_ip_stays_null(): void
    {
        $this->assertSame(
            [['serialNumber' => '20240413L10111', 'ip' => null]],
            Localkit::parseClients([['id' => 'd_t4_20240413L10111|timestamp=1']])
        );
    }

    public function test_an_ipv4_mapped_ipv6_address_is_normalised(): void
    {
        $this->assertSame(
            [['serialNumber' => '20240413L10111', 'ip' => '10.10.46.57']],
            Localkit::parseClients([
                (object) ['id' => 'd_t4_20240413L10111', 'ip' => '::ffff:10.10.46.57'],
            ])
        );
    }

    public function test_entries_without_a_serial_number_are_dropped(): void
    {
        $this->assertSame([], Localkit::parseClients([
            // Another client on the broker: not a device, so no XDevice marker.
            'some-app-client|timestamp=1',
            // Has the marker but no d_<type>_ prefix.
            'not-a-device|timestamp=1',
            // Object without an id.
            (object) ['ip' => '10.0.0.1'],
            // Object id that is not a device client id.
            (object) ['id' => 'web-ui', 'ip' => '10.0.0.2'],
            null,
            42,
            [],
        ]));
    }

    public function test_an_empty_payload_is_an_empty_list(): void
    {
        $this->assertSame([], Localkit::parseClients([]));
    }

    public function test_mixed_shapes_are_parsed_in_order(): void
    {
        $this->assertSame([
            ['serialNumber' => 'AAAA0001', 'ip' => null],
            ['serialNumber' => 'AAAA0002', 'ip' => '192.168.1.7'],
        ], Localkit::parseClients([
            'd_d4_AAAA0001|timestamp=1',
            (object) ['id' => 'd_d4_AAAA0002', 'ip' => '192.168.1.7'],
        ]));
    }

    public function test_an_object_with_a_wrongly_typed_ip_is_treated_as_unknown(): void
    {
        $client = new stdClass;
        $client->id = 'd_t4_20240413L10111';
        $client->ip = ['10.0.0.1'];

        $this->assertSame(
            [['serialNumber' => '20240413L10111', 'ip' => null]],
            Localkit::parseClients([$client])
        );
    }
}
