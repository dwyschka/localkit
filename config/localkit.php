<?php

// Most of these, and those in petkit.php and camera.php, can be changed in the
// panel (System -> Configuration). What is saved there overrides the values
// here, see App\Localkit\Settings.
return [
    'firmware_proxy' => env('LOCALKIT_FIRMWARE_PROXY', false),

    /*
    |--------------------------------------------------------------------------
    | HTTPS Hint
    |--------------------------------------------------------------------------
    |
    | The panel offers a link to the same page over https whenever it is opened
    | over plain http (App\Localkit\HttpsUpgrade). The container serves both,
    | with the self-signed certificate generated on first start,
    | but the two are published on different ports - 8080:80 and 8081:443 in
    | docker-compose.yml - so a plain scheme swap would link to a port that only
    | speaks http.
    |
    | `port` is the https port that link should carry. docker-compose.yml sets
    | it to 8081 because that file is the one that knows the mapping; 0 turns
    | the hint off entirely, for a deployment with no https side. Unset, the
    | request's own port is kept when it is non-standard.
    |
    | `trusted_proxies` is for a panel behind a reverse proxy that terminates
    | TLS: without it `$request->isSecure()` never sees the proxy's
    | X-Forwarded-Proto, so the panel thinks it is on http when it is not and
    | offers a link it should not. Comma-separated addresses, or * to trust the
    | calling address. Leave unset to trust no proxy - the shipped image
    | terminates TLS itself and sets HTTPS itself.
    |
    */
    'https' => [
        'port' => env('LOCALKIT_HTTPS_PORT'),
        // Send the panel (not the device API) from http to that https page,
        // see App\Http\Middleware\RedirectPanelToHttps.
        'redirect' => (bool) env('LOCALKIT_HTTPS_REDIRECT', true),
        'trusted_proxies' => env('LOCALKIT_TRUSTED_PROXIES'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations
    |--------------------------------------------------------------------------
    |
    | Optional smart-home integrations that receive device updates and
    | activity (App\Integrations\Integration). Each decides itself whether it
    | is enabled and runs isolated, so a broken or unreachable one never
    | affects the others or device handling.
    |
    */
    'integrations' => [
        App\Homeassistant\HomeassistantIntegration::class,
    ],

    'ota_repository' => env('OTA_REPOSITORY', 'https://tool.localkit.io'),

    /*
    | Optional shared token for the Home Assistant schedule-card service
    | endpoints (/6/schedule/...). Empty disables the check.
    */
    'schedule_card' => [
        'token' => env('LOCALKIT_SCHEDULE_TOKEN'),
    ],

    // Look for new versions of Localkit (on GitHub) and of the camera
    // installers (in the repository above) twice a day, see
    // App\Localkit\UpdateCheck.
    'update_check' => env('LOCALKIT_UPDATE_CHECK', true),

    /*
    |--------------------------------------------------------------------------
    | BLE Provisioning
    |--------------------------------------------------------------------------
    |
    | A device set up over Bluetooth from the panel carries the `provisioning`
    | flag. While it is set, every heartbeat hands the device this shell command
    | (over its `user_cmd.run_cmd` path, run as root) so its built-in telnetd is
    | brought up and stays reachable across reboots.
    |
    | It is intentionally idempotent - it only starts telnetd if none is already
    | running, so re-sending it each heartbeat never stacks processes. Plain
    | `telnetd` (no `-l`) keeps the device's own login prompt, so the
    | DEVICE_TELNET_USERNAME / DEVICE_TELNET_PASSWORD credentials apply. Override
    | it if a device needs a different command to expose telnet.
    |
    */
    'provisioning' => [
        'telnet_command' => env(
            'LOCALKIT_PROVISIONING_TELNET_COMMAND',
            'telnetd &'
        ),

        // Where Localkit starts numbering devices that sign up without an id
        // of their own, which is every device provisioned over BLE. See
        // Device::allocatePetkitId().
        'device_id_base' => (int) env('LOCALKIT_DEVICE_ID_BASE', 10000000),

        /*
         ^* Shell steps the wizard offers to run on the device once telnet is up
         * - the Localkit install scripts. Each is one command handed to the
         * device's shell over telnet, in order, with its output printed to the
         * wizard's console.
         *
         * Nothing is run without being asked for, and an empty list simply
         * means the wizard makes no offer. Each entry takes:
         *
         *   name        what the step is called in the console
         *   description one line on what it does, shown before it is run
         *   command     the shell command itself
         *
         * What a device needs differs per model - the scripts for each one are
         * listed at https://localkit.io/supported-devices.html.
         *
         * Credentials come from DEVICE_TELNET_USERNAME / DEVICE_TELNET_PASSWORD.
         */
        'install_steps' => [
        ],

        // The network the provisioning form opens with, for setups where every
        // device joins the same one. Both are only ever prefilled into the
        // form in the browser - the password is handed to the device over
        // Bluetooth and never posted back here. Leave unset to start empty.
        'default_ssid' => env('LOCALKIT_PROVISIONING_WIFI_SSID', ''),
        'default_password' => env('LOCALKIT_PROVISIONING_WIFI_PASSWORD', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cleanup Retention (see app:cleanup-activity-log)
    |--------------------------------------------------------------------------
    |
    | How long the Activity Log (History rows) and recordings (MediaFile
    | rows + their storage objects) are kept before the scheduled cleanup
    | prunes them. Media is expected to have a shorter retention than the
    | log itself, since recordings take up real disk space while a History
    | row is tiny.
    |
    */
    'retention' => [
        'activity_days' => (int) env('LOCALKIT_ACTIVITY_RETENTION_DAYS', 30),
        'media_days' => (int) env('LOCALKIT_MEDIA_RETENTION_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Device Object Storage (OCI / S3 emulation)
    |--------------------------------------------------------------------------
    |
    | PetKit camera devices (e.g. the D4s, deviceType 25) request short lived
    | upload credentials via `dev_oss_sts_info_new_v2` and then push their
    | event images, highlights, time lapses and video clips to object storage.
    |
    | Localkit answers with an OCI-shaped response but points every URL back at
    | itself. The `oci` emulation routes (see routes/web.php) then persist the
    | uploads to the `disk` below: the bundled Garage S3 service defined in
    | docker-compose.yml by default, or a local folder.
    |
    */
    'storage' => [
        // Answer `dev_oss_sts_info_new_v2` with a real capability set instead
        // of an empty payload. Disable to keep the device from uploading.
        'enabled' => env('LOCALKIT_STORAGE_ENABLE', true),

        // Reported storage backend type. The device speaks plain HTTP PUT/GET
        // against the URLs below regardless of this label.
        'type' => env('LOCALKIT_STORAGE_TYPE', 'oci'),

        // Public base URL the *device* uses to reach the emulation endpoints.
        // Must be reachable from the camera. Unset, it follows the address
        // devices send their API calls to (DeviceObjectStorage::endpoint()).
        'endpoint' => env('LOCALKIT_STORAGE_ENDPOINT'),

        // Cosmetic OCI namespace/bucket names echoed back in the response.
        'namespace' => env('LOCALKIT_STORAGE_NAMESPACE', 'localkit'),
        'bucket' => env('LOCALKIT_STORAGE_BUCKET', 'localkit'),

        // AES-128 key (16 chars) the device uses to encrypt uploaded objects.
        // Localkit stores the ciphertext as-is; it does not need to decrypt.
        'aes_key' => env('LOCALKIT_STORAGE_AES_KEY', 'ea8e77e149818f72'),

        // Decrypt objects in place as soon as dev_upload_file_info_v2 reports
        // their IV (see DevUploadFileInfoV2Controller). The object key is
        // computed as pathPrefix/fileId, confirmed against the device's
        // upload_file_by_oci (snprintf("%s%s/%s", parUrl, pathPrefix, fileId)).
        'decrypt_on_upload' => env('LOCALKIT_STORAGE_DECRYPT_ON_UPLOAD', true),

        // PetKit product type number echoed back when the device does not
        // report a numeric type itself (25 = YumShare Dual / d4sh).
        'device_type_code' => (int) env('LOCALKIT_STORAGE_DEVICE_TYPE', 25),

        // Validity windows handed to the device (seconds).
        'cycle_ttl' => (int) env('LOCALKIT_STORAGE_CYCLE_TTL', 30 * 24 * 3600),
        'par_ttl' => (int) env('LOCALKIT_STORAGE_PAR_TTL', 12 * 3600),

        // Capture cycle types the device is allowed to upload.
        'cycle_types' => [
            'eventImage',
            'highLight',
            'timeLapse',
            'dynamicVideo',
            'continuousVideo',
            'fullVideo',
        ],

        // Laravel filesystem disk the emulation routes read/write objects on.
        'disk' => env('LOCALKIT_STORAGE_DISK', 'localkit_storage'),
    ],
];
