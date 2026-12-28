<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'url' => '/storage/local',
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            // Root-relative by default so uploaded files resolve against whatever
            // host serves the panel (localhost, LAN IP, or the public domain).
            'url' => env('PUBLIC_DISK_URL', '/storage'),
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // Object storage backing the OCI/S3 emulation that PetKit camera
        // devices (e.g. the D4s) upload their event images and clips to. Which
        // of the two is used is picked in the panel (System -> Configuration ->
        // Storage); LOCALKIT_STORAGE_DISK is the default until then.
        //
        // Any S3-compatible service, by default the bundled Garage (see
        // docker-compose.yml).
        'localkit_storage' => [
            'driver' => env('LOCALKIT_S3_DRIVER', 's3'),
            'key' => env('LOCALKIT_S3_KEY'),
            'secret' => env('LOCALKIT_S3_SECRET'),
            'region' => env('LOCALKIT_S3_REGION', 'garage'),
            'bucket' => env('LOCALKIT_S3_BUCKET', 'localkit'),
            'endpoint' => env('LOCALKIT_S3_ENDPOINT', 'http://localkit-storage:3900'),
            'use_path_style_endpoint' => env('LOCALKIT_S3_PATH_STYLE', true),
            'throw' => false,
            'report' => false,
        ],

        // A plain folder. Fixed on purpose: devices read and write this disk
        // without a login, and the Media page can wipe it, so it must never
        // hold anything else. Mount a volume or network share there instead.
        'localkit_storage_local' => [
            'driver' => 'local',
            'root' => storage_path('app/recordings'),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
