<?php

namespace App\Homeassistant;

use PhpMqtt\Client\Facades\MQTT;
use Throwable;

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
            && filled(config('mqtt-client.connections.homeassistant-publisher.host'));
    }

    /**
     * @param array<int, array{0: string, 1: string, 2?: bool}> $messages [topic, payload, retain]
     */
    public static function publish(array $messages): void
    {
        try {
            $mqtt = MQTT::connection('homeassistant-publisher');

            foreach ($messages as $message) {
                $mqtt->publish($message[0], $message[1], 0, $message[2] ?? false);
            }
        } finally {
            // Disconnect even on failure: left open, the connection goes idle
            // until the broker times it out, and the next publish in this
            // process is written to the dead socket and lost.
            try {
                MQTT::disconnect('homeassistant-publisher');
            } catch (Throwable) {
            }
        }
    }
}
