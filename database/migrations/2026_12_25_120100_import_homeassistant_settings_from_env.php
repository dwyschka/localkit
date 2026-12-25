<?php

use App\Homeassistant\Settings;
use App\Models\Setting;
use Dotenv\Dotenv;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Home Assistant used to be configured through HOMEASSISTANT_* variables;
     * it is now configured in the panel only. Carry an existing setup over
     * once, so upgrading does not silently drop the integration.
     *
     * Read directly rather than through env(): with a cached config env()
     * returns null, and the .env file may be the only place the values live.
     * Container variables win over .env, as they did for env().
     */
    public function up(): void
    {
        if (Setting::where('key', 'like', 'homeassistant.%')->exists()) {
            return;
        }

        $file = base_path('.env');
        $dotenv = is_readable($file) ? Dotenv::parse(file_get_contents($file)) : [];
        $read = fn (string $name) => getenv($name) !== false ? getenv($name) : ($dotenv[$name] ?? null);

        $host = $read('HOMEASSISTANT_HOST');
        if (blank($host)) {
            return;
        }

        $values = array_filter([
            'host' => $host,
            'port' => $read('HOMEASSISTANT_PORT'),
            'username' => $read('HOMEASSISTANT_AUTH_USERNAME'),
            'password' => $read('HOMEASSISTANT_AUTH_PASSWORD'),
            'client_id' => $read('HOMEASSISTANT_CLIENT_ID'),
            'discovery_prefix' => $read('HOMEASSISTANT_DISCOVERY_PREFIX'),
        ], fn ($value) => filled($value));

        // LOCALKIT_HOMEASSISTANT_ENABLE defaulted to on.
        $enabled = $read('LOCALKIT_HOMEASSISTANT_ENABLE');
        $values['enabled'] = $enabled === null || filter_var($enabled, FILTER_VALIDATE_BOOL);

        Settings::save($values);
    }

    public function down(): void
    {
        //
    }
};
