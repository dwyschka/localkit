<?php

declare(strict_types=1);

use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\Repositories\MemoryRepository;

return [

    /*
    |--------------------------------------------------------------------------
    | Default MQTT Connection
    |--------------------------------------------------------------------------
    |
    | This setting defines the default MQTT connection returned when requesting
    | a connection without name from the facade.
    |
    */

    'default_connection' => 'localkit',

    /*
    |--------------------------------------------------------------------------
    | MQTT Connections
    |--------------------------------------------------------------------------
    |
    | These are the MQTT connections used by the application. You can also open
    | an individual connection from the application itself, but all connections
    | defined here can be accessed via name conveniently.
    |
    */

    'connections' => [
        'publisher' => [
            'host' => env('LOCALKIT_BROKER_HOST'),
            'port' => env('LOCALKIT_BROKER_PORT', 1883),
            'protocol' => MqttClient::MQTT_3_1_1,
            'client_id' => 'localkit_publisher',
            'use_clean_session' => false,
            'enable_logging' => env('MQTT_ENABLE_LOGGING', false),
            'log_channel' => env('MQTT_LOG_CHANNEL', null),
            'repository' => MemoryRepository::class,
            'connection_settings' => [
                'tls' => [
                    'enabled' => true,
                    'allow_self_signed_certificate' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'ca_file' => null,
                    'ca_path' => null,
                    'client_certificate_file' => null,
                    'client_certificate_key_file' => null,
                    'client_certificate_key_passphrase' => null,
                ],
                'auth' => [
                    'username' => null,
                    'password' => null,
                ],
                'last_will' => [
                    'topic' => null,
                    'message' => null,
                    'quality_of_service' => 0,
                    'retain' => false,
                ],
                'connect_timeout' => 60,
                'socket_timeout' => 5,
                'resend_timeout' => 10,
                'keep_alive_interval' =>60,
                'auto_reconnect' => [
                    'enabled' => true,
                    'max_reconnect_attempts' =>3,
                    'delay_between_reconnect_attempts' => 0,
                ],

            ],

        ],

        'localkit' => [
            'host' => env('LOCALKIT_BROKER_HOST'),
            'port' => env('LOCALKIT_BROKER_PORT', 1883),
            'protocol' => MqttClient::MQTT_3_1_1,
            'client_id' => 'localkit',
            'use_clean_session' => false,
            'enable_logging' => env('MQTT_ENABLE_LOGGING', false),
            'log_channel' => env('MQTT_LOG_CHANNEL', null),
            'repository' => MemoryRepository::class,
            'connection_settings' => [
                'tls' => [
                    'enabled' => true,
                    'allow_self_signed_certificate' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'ca_file' => null,
                    'ca_path' => null,
                    'client_certificate_file' => null,
                    'client_certificate_key_file' => null,
                    'client_certificate_key_passphrase' => null,
                ],
                'auth' => [
                    'username' => null,
                    'password' => null,
                ],
                'last_will' => [
                    'topic' => null,
                    'message' => null,
                    'quality_of_service' => 0,
                    'retain' => false,
                ],
                'connect_timeout' => 60,
                'socket_timeout' => 5,
                'resend_timeout' => 10,
                'keep_alive_interval' =>60,
                'auto_reconnect' => [
                    'enabled' => true,
                    'max_reconnect_attempts' =>3,
                    'delay_between_reconnect_attempts' => 0,
                ],

            ],

        ],

        // Host, port, credentials and client id are set from the panel
        // (System -> Configuration), see App\Homeassistant\Settings::apply().
        'homeassistant' => [

            // The host and port to which the client shall connect.
            'host' => null,
            'port' => 1883,

            // The MQTT protocol version used for the connection.
            'protocol' => MqttClient::MQTT_3_1_1,

            // A specific client id to be used for the connection. If omitted,
            // a random client id will be generated for each new connection.
            'client_id' => 'localkit_dev',

            // Whether a clean session shall be used and requested by the client.
            // A clean session will let the broker forget about subscriptions and
            // queued messages when the client disconnects. Also, if available,
            // data of a previous session will be deleted when connecting.
            'use_clean_session' => false,

            // Whether logging shall be enabled. The default logger will be used
            // with the log level as configured.
            'enable_logging' => false,

            // Which logging channel to use for logs produced by the MQTT client.
            // If left empty, the default log channel or stack is being used.
            'log_channel' => null,

            // Defines which repository implementation shall be used. Currently,
            // only a MemoryRepository is supported.
            'repository' => MemoryRepository::class,

            // Additional settings used for the connection to the broker.
            // All of these settings are entirely optional and have sane defaults.
            'connection_settings' => [

                // The TLS settings used for the connection. Must match the specified port.
                'tls' => [
                    'enabled' => false,
                    'allow_self_signed_certificate' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'ca_file' => null,
                    'ca_path' => null,
                    'client_certificate_file' => null,
                    'client_certificate_key_file' => null,
                    'client_certificate_key_passphrase' => null,
                ],

                // Credentials used for authentication and authorization.
                'auth' => [
                    'username' => null,
                    'password' => null,
                ],

                // Can be used to declare a last will during connection. The last will
                // is published by the broker when the client disconnects abnormally
                // (e.g. in case of a disconnect).
                'last_will' => [
                    'topic' => null,
                    'message' => null,
                    'quality_of_service' => 0,
                    'retain' => false,
                ],

                // The timeouts (in seconds) used for the connection. Some of these settings
                // are only relevant when using the event loop of the MQTT client.
                'connect_timeout' => 60,
                'socket_timeout' => 5,
                'resend_timeout' => 10,

                // The interval (in seconds) in which the client will send a ping to the broker,
                // if no other message has been sent.
                'keep_alive_interval' => 60,

                // Additional settings for the optional auto-reconnect. The delay between reconnect attempts is in seconds.
                'auto_reconnect' => [
                    'enabled' => true,
                    'max_reconnect_attempts' => 3,
                    'delay_between_reconnect_attempts' => 0,
                ],

            ],

        ],
        // Host, port, credentials and client id are set from the panel
        // (System -> Configuration), see App\Homeassistant\Settings::apply().
        'homeassistant-publisher' => [

            // The host and port to which the client shall connect.
            'host' => null,
            'port' => 1883,

            // The MQTT protocol version used for the connection.
            'protocol' => MqttClient::MQTT_3_1_1,

            // A specific client id to be used for the connection. If omitted,
            // a random client id will be generated for each new connection.
            'client_id' => 'localkit_publisher_dev',

            // Whether a clean session shall be used and requested by the client.
            // A clean session will let the broker forget about subscriptions and
            // queued messages when the client disconnects. Also, if available,
            // data of a previous session will be deleted when connecting.
            'use_clean_session' => false,

            // Whether logging shall be enabled. The default logger will be used
            // with the log level as configured.
            'enable_logging' => false,

            // Which logging channel to use for logs produced by the MQTT client.
            // If left empty, the default log channel or stack is being used.
            'log_channel' => null,

            // Defines which repository implementation shall be used. Currently,
            // only a MemoryRepository is supported.
            'repository' => MemoryRepository::class,

            // Additional settings used for the connection to the broker.
            // All of these settings are entirely optional and have sane defaults.
            'connection_settings' => [

                // The TLS settings used for the connection. Must match the specified port.
                'tls' => [
                    'enabled' => false,
                    'allow_self_signed_certificate' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'ca_file' => null,
                    'ca_path' => null,
                    'client_certificate_file' => null,
                    'client_certificate_key_file' => null,
                    'client_certificate_key_passphrase' => null,
                ],

                // Credentials used for authentication and authorization.
                'auth' => [
                    'username' => null,
                    'password' => null,
                ],

                // Can be used to declare a last will during connection. The last will
                // is published by the broker when the client disconnects abnormally
                // (e.g. in case of a disconnect).
                'last_will' => [
                    'topic' => null,
                    'message' => null,
                    'quality_of_service' => 0,
                    'retain' => false,
                ],

                // The timeouts (in seconds) used for the connection. Some of these settings
                // are only relevant when using the event loop of the MQTT client.
                // Kept short: publishes run inline while handling device messages,
                // so an unreachable Home Assistant broker must not stall them.
                'connect_timeout' => 3,
                'socket_timeout' => 5,
                'resend_timeout' => 10,

                // The interval (in seconds) in which the client will send a ping to the broker,
                // if no other message has been sent.
                'keep_alive_interval' => 60,

                // Additional settings for the optional auto-reconnect. The delay between reconnect attempts is in seconds.
                'auto_reconnect' => [
                    'enabled' => true,
                    'max_reconnect_attempts' => 3,
                    'delay_between_reconnect_attempts' => 0,
                ],

            ],

        ],
    ],

];
