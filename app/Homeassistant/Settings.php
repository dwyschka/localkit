<?php

namespace App\Homeassistant;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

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
     * @return array{enabled: bool, host: ?string, port: int, username: ?string, password: ?string, client_id: ?string, discovery_prefix: string}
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
        ];
    }

    public static function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (in_array($key, self::ENCRYPTED, true) && filled($value)) {
                $value = Crypt::encryptString($value);
            }

            Setting::updateOrCreate(
                ['key' => self::PREFIX . $key],
                ['value' => is_bool($value) ? (int) $value : $value],
            );
        }

        self::apply();
    }

    public static function apply(): void
    {
        $stored = self::stored();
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

            if (filled($stored['client_id'] ?? null)) {
                $config["{$path}.client_id"] = $stored['client_id'] . $suffix;
            }
        }

        config($config);
    }

    /** @return array<string, mixed> */
    private static function stored(): array
    {
        try {
            $rows = Setting::where('key', 'like', self::PREFIX . '%')->pluck('value', 'key');
        } catch (Throwable) {
            // Not migrated yet (fresh install, artisan migrate itself).
            return [];
        }

        $stored = [];
        foreach ($rows as $key => $value) {
            $key = substr($key, strlen(self::PREFIX));

            if (in_array($key, self::ENCRYPTED, true) && filled($value)) {
                try {
                    $value = Crypt::decryptString($value);
                } catch (Throwable) {
                    // APP_KEY changed: the value is unreadable, fall back to the default.
                    continue;
                }
            }

            $stored[$key] = $value === '' ? null : $value;
        }

        return $stored;
    }
}
