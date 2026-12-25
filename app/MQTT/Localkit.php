<?php

namespace App\MQTT;

use App\Models\Device;
use stdClass;

class Localkit
{
    protected static $regEx = '/d_[a-z0-9]{2,4}_(?<serialNumber>[^|&,]+)/i';

    protected static array $topics = [
        'localkit/clients',
    ];

    public static function isLocalkitTopic($topic): bool
    {
        return in_array($topic, self::$topics);
    }

    public static function route(string $topic, array $message)
    {
        switch ($topic) {
            case 'localkit/clients':
                self::setDeviceStatus($message);
        }
    }

    /**
     * Normalise a `localkit/clients` payload to client entries.
     *
     * Broker and app are deployed independently, so two shapes are live at
     * once: a bare client id string (what the deployed broker publishes) and
     * `{"id": "<client id>", "ip": "<ipv4>"|null}`. Both are accepted.
     *
     * A legacy string is a device when it carries the `|timestamp=` marker a
     * device appends to its MQTT client id - that is what separates it from
     * every other client on the broker. An object id usually has no marker
     * (the broker is free to publish the bare id), so there the marker is
     * optional and the id has to be a complete device client id instead:
     * `d_<type>_<serial>` with no query string of its own.
     *
     * @param  array<int, string|object|array>  $message
     * @return array<int, array{serialNumber: string, ip: ?string}>
     */
    public static function parseClients(array $message): array
    {
        $clients = [];

        foreach ($message as $client) {
            $legacy = is_string($client);

            if ($legacy) {
                if (! str_contains($client, '|timestamp=')) {
                    continue;
                }

                $id = $client;
                $ip = null;
            } elseif ($client instanceof stdClass) {
                $id = $client->id ?? null;
                $ip = $client->ip ?? null;
            } elseif (is_array($client)) {
                $id = $client['id'] ?? null;
                $ip = $client['ip'] ?? null;
            } else {
                continue;
            }

            if (! is_string($id)) {
                continue;
            }

            // Without the marker, require the whole id to be the device client
            // id - a browser's `d_...`-looking topic client would otherwise be
            // taken for a device.
            if (! $legacy && ! str_contains($id, '|timestamp=') && ! preg_match('/^d_[a-z0-9]{2,4}_[^|&,\s]+$/i', $id)) {
                continue;
            }

            if (! preg_match(self::$regEx, $id, $match)) {
                continue;
            }

            $serialNumber = $match['serialNumber'];

            if ($serialNumber === '') {
                continue;
            }

            $clients[] = [
                'serialNumber' => $serialNumber,
                'ip' => self::normalizeIp($ip),
            ];
        }

        return $clients;
    }

    /**
     * The broker already strips the `::ffff:` prefix of an IPv4-mapped IPv6
     * source address; do it again so an un-normalised payload cannot put
     * "::ffff:10.0.0.1" into the panel or an RTSP URL.
     */
    private static function normalizeIp(mixed $ip): ?string
    {
        if (! is_string($ip)) {
            return null;
        }

        $ip = trim($ip);

        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }

        return $ip === '' ? null : $ip;
    }

    private static function setDeviceStatus(array $message)
    {
        // serial number => source address at the broker (null when unknown).
        // A device that reconnects can appear twice; never let a null address
        // replace one we already have.
        $onlineDevices = [];
        foreach (self::parseClients($message) as $client) {
            $serialNumber = $client['serialNumber'];

            if (! array_key_exists($serialNumber, $onlineDevices) || $onlineDevices[$serialNumber] === null) {
                $onlineDevices[$serialNumber] = $client['ip'];
            }
        }

        // Device::all() hydrates fresh models on every message, so values
        // merged into `configuration` cannot overwrite a newer panel edit.
        Device::all()->each(function (Device $device) use ($onlineDevices) {
            $serialNumber = $device->serial_number;
            $connected = array_key_exists($serialNumber, $onlineDevices);

            // Works on the stored array, which is what the panel and every
            // state handler write; reading it cannot trigger a history query
            // just to learn an address.
            $configuration = $device->configuration ?? [];

            $currentIp = $configuration['states']['ipAddress'] ?? null;
            $currentIp = is_string($currentIp) && $currentIp !== '' ? $currentIp : null;

            $brokerIp = $connected ? $onlineDevices[$serialNumber] : null;

            // PurobotMax's "Keep manual IP": an address typed into the panel
            // is the user's explicit choice and is never replaced.
            $overridden = (bool) ($configuration['states']['ipAddressOverride'] ?? false);

            // A disconnect keeps the last known address - it is still the
            // device's address, and clearing it would break RTSP/telnet until
            // the next connect.
            $newIp = $brokerIp !== null && ! $overridden ? $brokerIp : $currentIp;

            $changes = [];

            if ((bool) $device->mqtt_connected !== $connected) {
                $changes['mqtt_connected'] = $connected;
            }

            if ($newIp !== $currentIp) {
                $configuration['states']['ipAddress'] = $newIp;
                $changes['configuration'] = $configuration;
            }

            // Nothing changed: no write, no Home Assistant publish, and above
            // all no device push.
            if ($changes === []) {
                return;
            }

            // One save for both fields. updated() publishes the new state to
            // Home Assistant; propertyChange() only looks at `settings`, which
            // is untouched here, so an IP write pushes no settings.
            $device->update($changes);
        });
    }
}
