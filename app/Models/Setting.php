<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Settings edited in the panel (System -> Configuration), see
 * App\Localkit\Settings and App\Homeassistant\Settings.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    /**
     * Every stored value below $prefix, keyed without it.
     *
     * @param  list<string>  $encrypted  keys (without prefix) encrypted at rest
     * @return array<string, mixed>
     */
    public static function read(string $prefix, array $encrypted = []): array
    {
        try {
            $rows = self::where('key', 'like', $prefix . '%')->pluck('value', 'key');
        } catch (Throwable) {
            // Not migrated yet (fresh install, artisan migrate itself).
            return [];
        }

        $stored = [];
        foreach ($rows as $key => $value) {
            $key = substr($key, strlen($prefix));

            if (in_array($key, $encrypted, true) && filled($value)) {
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

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $encrypted  keys (without prefix) encrypted at rest
     */
    public static function write(string $prefix, array $values, array $encrypted = []): void
    {
        foreach ($values as $key => $value) {
            if (in_array($key, $encrypted, true) && filled($value)) {
                $value = Crypt::encryptString($value);
            }

            self::updateOrCreate(
                ['key' => $prefix . $key],
                ['value' => is_bool($value) ? (int) $value : $value],
            );
        }
    }
}
