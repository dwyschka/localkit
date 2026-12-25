<?php

namespace App\Homeassistant;

use App\MQTT\Broker;
use PhpMqtt\Client\Contracts\MqttClient;

/**
 * MQTT transport to the Home Assistant broker. Failures are left to the
 * caller - HomeassistantIntegration runs under IntegrationDispatcher, which
 * contains and logs them.
 */
class Publisher
{
    public static function enabled(): bool
    {
        return (bool) config('app.enable.homeassistant')
            && filled(config('mqtt-client.connections.homeassistant.host'));
    }

    /**
     * @param array<int, array{0: string, 1: string, 2?: bool}> $messages [topic, payload, retain]
     */
    public static function publish(array $messages): void
    {
        Broker::homeassistant()->using(function (MqttClient $mqtt) use ($messages) {
            foreach ($messages as $message) {
                $mqtt->publish($message[0], $message[1], 0, $message[2] ?? false);
            }
        });
    }
}
