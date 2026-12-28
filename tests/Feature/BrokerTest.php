<?php

namespace Tests\Feature;

use App\MQTT\Broker;
use Mockery;
use PhpMqtt\Client\Contracts\MqttClient;
use RuntimeException;
use Tests\TestCase;

/** A process publishes over the connection it listens on, or over a short-lived one. */
class BrokerTest extends TestCase
{
    /** @return Broker&object{configs: array<int, array>} */
    private function broker(MqttClient ...$clients): Broker
    {
        return new class('localkit', $clients) extends Broker {
            public array $configs = [];

            public function __construct(string $connection, private array $clients)
            {
                parent::__construct($connection);
            }

            protected function connect(array $config): MqttClient
            {
                $this->configs[] = $config;

                return array_shift($this->clients);
            }
        };
    }

    public function test_a_listening_process_publishes_over_the_same_connection(): void
    {
        $listener = Mockery::mock(MqttClient::class);
        $listener->shouldReceive('isConnected')->andReturn(true);
        $listener->shouldReceive('publish')->twice();
        $listener->shouldNotReceive('disconnect');

        $broker = $this->broker($listener);
        $this->assertSame($listener, $broker->listen());
        $broker->publish('a', '1');
        $broker->publish('b', '2');

        $this->assertCount(1, $broker->configs);
        $this->assertSame('localkit', $broker->configs[0]['client_id']);
    }

    public function test_any_other_process_connects_per_publish_without_a_fixed_client_id(): void
    {
        $client = Mockery::mock(MqttClient::class);
        $client->shouldReceive('isConnected')->andReturn(true);
        $client->shouldReceive('publish')->once()->with('a', '1', 0, true);
        $client->shouldReceive('disconnect')->once();

        $broker = $this->broker($client);
        $broker->publish('a', '1', true);

        $config = $broker->configs[0];
        $this->assertNull($config['client_id']);
        $this->assertTrue($config['use_clean_session']);
        $this->assertFalse($config['connection_settings']['auto_reconnect']['enabled']);
        $this->assertTrue($config['connection_settings']['tls']['enabled']);
    }

    public function test_it_disconnects_when_building_a_message_fails(): void
    {
        $client = Mockery::mock(MqttClient::class);
        $client->shouldReceive('isConnected')->andReturn(true);
        $client->shouldReceive('disconnect')->once();

        $this->expectException(RuntimeException::class);
        $this->broker($client)->using(fn () => throw new RuntimeException('malformed schedule'));
    }

    public function test_a_changed_setting_is_used_by_the_next_connection(): void
    {
        $client = fn () => Mockery::mock(MqttClient::class, ['isConnected' => false, 'publish' => null]);
        $broker = $this->broker($client(), $client());

        $broker->publish('a', '1');
        config(['mqtt-client.connections.localkit.host' => 'new-host']);
        $broker->publish('a', '1');

        $this->assertSame('new-host', $broker->configs[1]['host']);
    }

    public function test_each_broker_is_shared_within_the_process(): void
    {
        $this->assertSame(Broker::devices(), Broker::devices());
        $this->assertNotSame(Broker::devices(), Broker::homeassistant());
    }
}
