<?php

return [
    /*
     * Where devices are told to send their API calls. Both knobs are read by
     * App\Petkit\ProvisionServer, which is the single place the address is
     * resolved - the BLE wizard and `dev_serverinfo` (HTTP and MQTT) all ask it,
     * so a device is never handed two different answers.
     *
     * `provision_server` is a whole URL and wins; `local_ip` is the older knob
     * that takes this host's LAN address and is wrapped in http://.../6/. With
     * neither set, ProvisionServer::DEFAULT points at PetKit's European API.
     *
     * `local_ip` has no default of its own any more: 127.0.0.1 was never
     * reachable from a device, and giving it a fallback here would silently
     * outrank the default. LOCALKIT_STORAGE_ENDPOINT (config/localkit.php) reads
     * PETKIT_LOCAL_IP separately and keeps its own fallback.
     */
    'provision_server' => env('PETKIT_PROVISION_SERVER'),
    'local_ip' => env('PETKIT_LOCAL_IP'),
    'discovery_prefix' => env('HOMEASSISTANT_DISCOVERY_PREFIX', 'homeassistant'),
    'bypass_auth' => env('BYPASS_AUTH', true),
    'bypass_auth_id' => env('BYPASS_AUTH_ID', 1),
    'homeassistant' => [
        'enabled' => env('HOMEASSISTANT_ENABLED', false),
    ],

    // Root telnet credentials for NextGen devices' built-in telnetd (see
    // DeviceActions::actions()'s "Reboot (Telnet)" action) - no default
    // here deliberately, set these in your own untracked .env.
    'telnet_username' => env('DEVICE_TELNET_USERNAME', 'root'),
    'telnet_password' => env('DEVICE_TELNET_PASSWORD', 'while(&P'),
];
