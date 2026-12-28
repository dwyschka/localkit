<?php

namespace App\Localkit;

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

/**
 * Localkit's own settings, edited in the panel (System -> Configuration).
 *
 * A stored value overrides the config one, so .env keeps supplying the default
 * for every section never saved in the panel. apply() runs on every boot, and
 * on each message in the long-running device listener.
 */
class Settings
{
    /** Section on the page => field => config key it overrides. */
    private const FIELDS = [
        'server' => [
            'provision_server' => 'petkit.provision_server',
            'local_ip' => 'petkit.local_ip',
        ],
        'bluetooth' => [
            'ssid' => 'localkit.provisioning.default_ssid',
            'password' => 'localkit.provisioning.default_password',
        ],
        'telnet' => [
            'username' => 'petkit.telnet_username',
            'password' => 'petkit.telnet_password',
        ],
        'firmware' => [
            'repository' => 'localkit.ota_repository',
            'proxy' => 'localkit.firmware_proxy',
        ],
        'updates' => [
            'enabled' => 'localkit.update_check',
        ],
        'live' => [
            'audio' => 'camera.live.audio',
            'max_duration' => 'camera.live.max_duration',
        ],
        'thumbnails' => [
            'ttl' => 'camera.thumbnail.ttl',
            'timeout' => 'camera.thumbnail.timeout',
        ],
        'recordings' => [
            'enabled' => 'localkit.storage.enabled',
            'endpoint' => 'localkit.storage.endpoint',
            'decrypt' => 'localkit.storage.decrypt_on_upload',
        ],
        'filesystem' => [
            'disk' => 'localkit.storage.disk',
            'endpoint' => 'filesystems.disks.localkit_storage.endpoint',
            'region' => 'filesystems.disks.localkit_storage.region',
            'bucket' => 'filesystems.disks.localkit_storage.bucket',
            'key' => 'filesystems.disks.localkit_storage.key',
            'secret' => 'filesystems.disks.localkit_storage.secret',
            'path_style' => 'filesystems.disks.localkit_storage.use_path_style_endpoint',
        ],
        'retention' => [
            'activity_days' => 'localkit.retention.activity_days',
            'media_days' => 'localkit.retention.media_days',
        ],
    ];

    /** Encrypted at rest and never sent to the browser. */
    private const SECRET = ['bluetooth.password', 'telnet.password', 'filesystem.secret'];

    private const BOOLEAN = ['firmware.proxy', 'updates.enabled', 'live.audio', 'recordings.enabled', 'recordings.decrypt', 'filesystem.path_style'];

    private const INTEGER = ['live.max_duration', 'thumbnails.ttl', 'thumbnails.timeout', 'retention.activity_days', 'retention.media_days'];

    /**
     * The values in effect, by section, with secrets blanked.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function forForm(): array
    {
        $sections = [];

        foreach (self::FIELDS as $section => $fields) {
            foreach ($fields as $field => $configKey) {
                $sections[$section][$field] = self::isSecret($section, $field)
                    ? null
                    : self::cast("{$section}.{$field}", config($configKey));
            }
        }

        return $sections;
    }

    public static function isSecret(string $section, string $field): bool
    {
        return in_array("{$section}.{$field}", self::SECRET, true);
    }

    public static function hasValue(string $section, string $field): bool
    {
        return filled(config(self::FIELDS[$section][$field]));
    }

    /** Stores a section's values. A blank secret keeps the current one. */
    public static function save(string $section, array $values): void
    {
        $stored = [];

        foreach (array_intersect_key($values, self::FIELDS[$section]) as $field => $value) {
            if (self::isSecret($section, $field) && blank($value)) {
                continue;
            }

            $stored["{$section}.{$field}"] = $value;
        }

        Setting::write('', $stored, self::SECRET);

        self::apply();

        // Disks are built once and kept, so one resolved earlier has the old credentials.
        Storage::forgetDisk('localkit_storage');
    }

    public static function apply(): void
    {
        $stored = Setting::read('', self::SECRET);
        $config = [];

        foreach (self::FIELDS as $section => $fields) {
            foreach ($fields as $field => $configKey) {
                $key = "{$section}.{$field}";

                if (array_key_exists($key, $stored)) {
                    $config[$configKey] = self::cast($key, $stored[$key]);
                }
            }
        }

        config($config);
    }

    /**
     * Config of the disk the given (not yet saved) filesystem values describe.
     *
     * @return array<string, mixed>
     */
    public static function diskConfig(array $values): array
    {
        $disk = (array) config("filesystems.disks.{$values['disk']}");
        $prefix = "filesystems.disks.{$values['disk']}.";

        foreach (self::FIELDS['filesystem'] as $field => $configKey) {
            $skip = ! array_key_exists($field, $values)
                || ! str_starts_with($configKey, $prefix)
                || (self::isSecret('filesystem', $field) && blank($values[$field]));

            if (! $skip) {
                $disk[substr($configKey, strlen($prefix))] = self::cast("filesystem.{$field}", $values[$field]);
            }
        }

        return $disk;
    }

    private static function cast(string $key, mixed $value): mixed
    {
        return match (true) {
            in_array($key, self::BOOLEAN, true) => (bool) $value,
            in_array($key, self::INTEGER, true) => (int) $value,
            default => $value,
        };
    }
}
