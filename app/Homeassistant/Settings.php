<?php

namespace App\Homeassistant;

use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * Home Assistant connection settings, edited in the panel (System ->
 * Configuration) - the only place they are configured. Unsaved values fall
 * back to the defaults in config/ (disabled, no host).
 *
 * apply() writes the stored values into the runtime config. It runs on every
 * boot, and again before each publish so the long-running device listener
 * picks up a change without a restart.
 */
class Settings
{
    private const PREFIX = 'homeassistant.';

    /** Stored keys, encrypted at rest. */
    private const ENCRYPTED = ['password'];

    /**
     * The settings as currently in effect (stored value, else config default).
     *
     * @return array{enabled: bool, host: ?string, port: int, username: ?string, password: ?string, client_id: ?string, discovery_prefix: string, tls: bool, tls_self_signed: bool}
     */
    public static function current(): array
    {
        self::apply();

        $connection = config('mqtt-client.connections.homeassistant');

        return [
            'enabled' => (bool) config('app.enable.homeassistant'),
            'host' => $connection['host'] ?? null,
            'port' => (int) ($connection['port'] ?? 1883),
            'username' => $connection['connection_settings']['auth']['username'] ?? null,
            'password' => $connection['connection_settings']['auth']['password'] ?? null,
            // Stored without the per-connection suffix apply() appends.
            'client_id' => Str::beforeLast($connection['client_id'] ?? '', '_dev') ?: null,
            'discovery_prefix' => config('petkit.discovery_prefix'),
            'tls' => (bool) ($connection['connection_settings']['tls']['enabled'] ?? false),
            'tls_self_signed' => (bool) ($connection['connection_settings']['tls']['allow_self_signed_certificate'] ?? false),
        ];
    }

    public static function save(array $values): void
    {
        Setting::write(self::PREFIX, $values, self::ENCRYPTED);

        self::apply();
    }

    public static function apply(): void
    {
        $stored = Setting::read(self::PREFIX, self::ENCRYPTED);
        $config = [];

        if (array_key_exists('enabled', $stored)) {
            $config['app.enable.homeassistant'] = (bool) $stored['enabled'];
        }

        if (array_key_exists('discovery_prefix', $stored) && filled($stored['discovery_prefix'])) {
            $config['petkit.discovery_prefix'] = $stored['discovery_prefix'];
        }

        // Both connections - the command listener and the publisher - talk to
        // the same broker; only their client ids differ.
        foreach (['homeassistant' => '_dev', 'homeassistant-publisher' => '_publisher_dev'] as $connection => $suffix) {
            $path = "mqtt-client.connections.{$connection}";

            foreach (['host' => 'host', 'port' => 'port', 'username' => 'connection_settings.auth.username', 'password' => 'connection_settings.auth.password'] as $key => $target) {
                if (array_key_exists($key, $stored)) {
                    $config["{$path}.{$target}"] = $key === 'port' ? (int) $stored[$key] : $stored[$key];
                }
            }

            if (array_key_exists('tls', $stored)) {
                $config["{$path}.connection_settings.tls.enabled"] = (bool) $stored['tls'];
            }

            if (array_key_exists('tls_self_signed', $stored)) {
                $selfSigned = (bool) $stored['tls_self_signed'];
                $config["{$path}.connection_settings.tls.allow_self_signed_certificate"] = $selfSigned;
                // A self-signed certificate has no chain to verify, and rarely the right name.
                $config["{$path}.connection_settings.tls.verify_peer"] = ! $selfSigned;
                $config["{$path}.connection_settings.tls.verify_peer_name"] = ! $selfSigned;
            }

            if (filled($stored['client_id'] ?? null)) {
                $config["{$path}.client_id"] = $stored['client_id'] . $suffix;
            }
        }

        config($config);
    }
}
