<?php
return [
    /*
     * Camera equipped devices expose a plain RTSP server on their local IP -
     * there is no HTTP API and no stream index to query. The URL is
     * always rtsp://<ip>:8554/stream0, so it is derived from the device's IP
     * rather than discovered.
     */
    'rtsp' => [
        'port' => (int) env('CAMERA_RTSP_PORT', 8554),
        'path' => env('CAMERA_RTSP_PATH', 'stream0'),
        'user' => env('CAMERA_RTSP_USER', null),
        'password' => env('CAMERA_RTSP_PASSWORD', null),

        // RTSP over TCP - UDP loses packets on busy WiFi and the resulting
        // corrupt frames are worse than the slightly higher latency.
        'transport' => env('CAMERA_RTSP_TRANSPORT', 'tcp'),

        // Seconds without any data before a camera counts as unreachable.
        'timeout' => (int) env('CAMERA_RTSP_TIMEOUT', 10),
    ],

    'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),

    // Pan control for devices with a motor (Purobot Ultra / T6). raptor's
    // `rptz -s` serves GET /ptz?cmd=...&password=... on the device's IP; the
    // port and password are the [ptz] http_port/password of its raptor.conf.
    'ptz' => [
        'port' => (int) env('CAMERA_PTZ_PORT', 8081),
        'password' => env('CAMERA_PTZ_PASSWORD', 'localkit'),
        'timeout' => (int) env('CAMERA_PTZ_TIMEOUT', 3),
    ],

    // Camera previews (device list, Media section) are a stored still frame
    // grabbed from RTSP with ffmpeg instead of a live stream. One older than
    // the ttl is still shown while a new one is fetched in the background.
    'thumbnail' => [
        'ttl' => (int) env('CAMERA_THUMBNAIL_TTL', 60),        // seconds between pictures
        'timeout' => (int) env('CAMERA_THUMBNAIL_TIMEOUT', 10), // ffmpeg timeout
    ],

    // Live view over WebRTC, for cameras running raptor's `rwd` (its [webrtc]
    // http_port, with https = false). Starts faster and lags less; the player
    // falls back to the stream below where it is not available.
    'webrtc' => [
        'enabled' => (bool) env('CAMERA_WEBRTC', true),
        'port' => (int) env('CAMERA_WEBRTC_PORT', 8555),
        'timeout' => (int) env('CAMERA_WEBRTC_TIMEOUT', 3),

        // The username/password of that section. rwd asks for a login only if
        // both are set there; without one, everyone on the network can watch
        // and talk through the camera.
        'username' => env('CAMERA_WEBRTC_USERNAME'),
        'password' => env('CAMERA_WEBRTC_PASSWORD'),
    ],

    // Live view: ffmpeg remuxes RTSP into MPEG-TS which mpegts.js plays in the
    // browser (see public/js/localkit/camera-stream.js).
    'live' => [
        // Video is passed through untouched; audio has to be re-encoded to AAC
        // because the devices send G.711/PCM, which MSE cannot decode. It is
        // only fetched once a viewer unmutes. Set false to never offer it.
        'audio' => (bool) env('CAMERA_LIVE_AUDIO', true),

        // Hard ceiling per viewer, in seconds. The stream normally ends when
        // the browser disconnects; this only catches connections that never do.
        'max_duration' => (int) env('CAMERA_LIVE_MAX_DURATION', 3600),
    ],
];
