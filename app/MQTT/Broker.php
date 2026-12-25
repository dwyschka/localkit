<?php

namespace App\MQTT;

use Closure;
use PhpMqtt\Client\ConnectionManager;
use PhpMqtt\Client\Contracts\MqttClient;

/**
 * One MQTT broker, and the only way this app talks to it.
 *
 * A process holds at most one connection per broker. A service that listens
 * publishes over the connection it listens on, whose loop keeps it alive.
 * Everything else (a panel request, a job) has no loop to answer the broker's
 * keep-alive, so it connects, publishes and disconnects again.
 */
class Broker
{
    /** Seconds a panel request or a listener may be held up by a dead broker. */
    private const PUBLISH_CONNECT_TIMEOUT = 3;

    private ?MqttClient $listener = null;

    /** @param string $connection key in config/mqtt-client.php */
    public function __construct(private readonly string $connection)
    {
    }

    /** The broker the devices are connected to. */
    public static function devices(): self
    {
        return app('mqtt.devices');
    }

    public static function homeassistant(): self
    {
        return app('mqtt.homeassistant');
    }

    /**
     * Opens the connection a long-running service subscribes on. The caller
     * has to run its loop(); from here on this process publishes over it too.
     */
    public function listen(): MqttClient
    {
        return $this->listener = $this->connect(config($this->configKey()));
    }

    public function send(AnswerDTO $message): void
    {
        $this->publish($message->getTopic(), $message->getMessage());
    }

    public function publish(string $topic, string $message, bool $retain = false): void
    {
        $this->using(fn (MqttClient $mqtt) => $mqtt->publish($topic, $message, 0, $retain));
    }

    /**
     * Runs the callback with an open connection: to publish several messages
     * at once, or to build one only when it can go out immediately.
     *
     * @param Closure(MqttClient): mixed $callback
     */
    public function using(Closure $callback): void
    {
        if ($this->listener?->isConnected()) {
            $callback($this->listener);

            return;
        }

        $mqtt = $this->connect($this->shortLivedConfig());

        try {
            $callback($mqtt);
        } finally {
            if ($mqtt->isConnected()) {
                $mqtt->disconnect();
            }
        }
    }

    /**
     * Same broker and credentials, but a random client id: a broker drops the
     * older of two clients sharing one, so a fixed id would let concurrent
     * requests cut each other off. Such a session must not outlive the
     * connection, and the library allows no automatic reconnect for it.
     */
    private function shortLivedConfig(): array
    {
        return array_replace_recursive(config($this->configKey()), [
            'client_id' => null,
            'use_clean_session' => true,
            'connection_settings' => [
                'connect_timeout' => self::PUBLISH_CONNECT_TIMEOUT,
                'auto_reconnect' => ['enabled' => false],
            ],
        ]);
    }

    /**
     * Not through the MQTT facade: it keeps the config it was first used with,
     * so a listener would never see a change made in the panel.
     */
    protected function connect(array $config): MqttClient
    {
        $manager = new ConnectionManager(app(), ['connections' => [$this->connection => $config]]);

        return $manager->connection($this->connection);
    }

    private function configKey(): string
    {
        return "mqtt-client.connections.{$this->connection}";
    }
}
