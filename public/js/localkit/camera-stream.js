/*
 * Live camera view for the device detail page.
 *
 * The devices only speak RTSP, which no browser can play, so localkit remuxes
 * the stream to MPEG-TS over plain HTTP (see CameraLiveController) and
 * mpegts.js hands those bytes to Media Source Extensions here. Nothing is
 * transcoded on the way, so what arrives is whatever the camera encoded -
 * usually H.264.
 *
 * Markup contract (resources/views/camera_stream.blade.php):
 *
 *   <div data-localkit-camera data-src="/camera/7/live.ts" data-audio="1" data-state="idle">
 *     <video data-localkit-camera-video hidden></video>
 *     <button data-localkit-camera-start>…</button>
 *     <span data-localkit-camera-status></span>
 *   </div>
 *
 * data-state is idle | connecting | playing and is what the stylesheet keys
 * the LIVE badge off, so the badge cannot show while nothing is streaming.
 *
 * The stream carries no audio until the viewer unmutes, which reconnects with
 * ?audio=1. MSE only plays where both tracks have data, and some cameras send a
 * broken audio track - if the picture freezes with sound on, it is dropped
 * again.
 *
 * The stream is not started on page load. Every viewer holds an RTSP session
 * open on the device for as long as they watch, and the cameras only tolerate
 * a handful at a time - so playback begins when someone asks for it, and the
 * connection is torn down as soon as the element leaves the page.
 */
(function () {
    'use strict';

    var ATTACHED = '__localkitCameraAttached';
    var DESTROY = '__localkitCameraDestroy';
    var attached = [];

    // Seconds. The cameras sit on WiFi and deliver in bursts, so playback keeps
    // some distance to the live edge instead of running dry on every hiccup.
    // Outside MIN..MAX it plays 10% slower or faster until it is back at TARGET;
    // seeking there instead would empty the buffer.
    var MIN_LATENCY = 1;
    var TARGET_LATENCY = 1.5;
    var MAX_LATENCY = 3;
    // Too far behind to catch up by playing faster, e.g. after the tab was in
    // the background.
    var SEEK_LATENCY = 8;
    // How long the picture may stand still with sound on, and how long it may
    // take to appear.
    var AUDIO_STALL = 3;
    var AUDIO_START = 8;

    function attach(container) {
        if (container[ATTACHED]) {
            return;
        }
        container[ATTACHED] = true;
        attached.push(container);

        var video = container.querySelector('[data-localkit-camera-video]');
        var startButton = container.querySelector('[data-localkit-camera-start]');
        var status = container.querySelector('[data-localkit-camera-status]');
        // Absolute, because the demuxer runs in a worker created from a blob:
        // URL - there is no page base there to resolve a root-relative path
        // against, and fetch() inside the worker fails outright.
        var src = new URL(container.getAttribute('data-src'), window.location.href).href;
        var player = null;
        var watchdog = null;
        var audio = false;
        var notice = '';
        var audioOffered = container.getAttribute('data-audio') === '1';

        function say(message) {
            if (status) {
                status.textContent = message || '';
            }
        }

        function destroy() {
            window.clearInterval(watchdog);

            if (!player) {
                return;
            }

            try {
                player.pause();
                player.unload();
                player.detachMediaElement();
                player.destroy();
            } catch (e) {
                // Tearing down a player that already errored throws; the
                // element is going away either way.
            }

            player = null;
        }

        function setState(state) {
            container.setAttribute('data-state', state);
        }

        function stop() {
            destroy();

            if (startButton) {
                startButton.hidden = false;
            }
            video.hidden = true;
            setState('idle');
        }

        function watch() {
            var lastTime = video.currentTime;
            var movedAt = Date.now();

            watchdog = window.setInterval(function () {
                var buffered = video.buffered;

                if (video.paused || video.currentTime !== lastTime) {
                    lastTime = video.currentTime;
                    movedAt = Date.now();
                } else if (audio && Date.now() - movedAt > (lastTime > 0 ? AUDIO_STALL : AUDIO_START) * 1000) {
                    video.muted = true;
                    start(false, 'Sound froze the picture and was switched off.');
                    return;
                }

                if (!video.paused && buffered.length) {
                    var edge = buffered.end(buffered.length - 1);
                    var latency = edge - video.currentTime;

                    if (latency > SEEK_LATENCY) {
                        video.currentTime = edge - TARGET_LATENCY;
                    } else if (latency > MAX_LATENCY) {
                        video.playbackRate = 1.1;
                    } else if (latency < MIN_LATENCY) {
                        video.playbackRate = 0.9;
                    } else if ((latency - TARGET_LATENCY) * (video.playbackRate - 1) <= 0) {
                        video.playbackRate = 1;
                    }
                }
            }, 250);
        }

        function start(withAudio, message) {
            if (!window.mpegts || !window.mpegts.isSupported()) {
                say('Live view needs Media Source Extensions - try Chrome, Edge or Firefox on desktop or Android.');
                if (startButton) {
                    startButton.disabled = true;
                }
                return;
            }

            destroy();
            audio = withAudio;
            notice = message;
            say('Connecting to camera…');

            if (startButton) {
                startButton.hidden = true;
            }
            video.hidden = false;
            setState('connecting');

            player = window.mpegts.createPlayer(
                { type: 'mpegts', isLive: true, url: audio ? src + '?audio=1' : src, hasAudio: audio },
                {
                    enableWorker: true,
                    enableStashBuffer: false,
                    autoCleanupSourceBuffer: true,
                },
            );

            player.on(window.mpegts.Events.ERROR, function (type, detail) {
                // A 503 here means the device has no IP yet or ffmpeg could not
                // reach it; everything else is a stream that died mid-flight.
                say('Stream unavailable (' + type + ': ' + detail + ').');
                stop();
            });

            // The server ends the stream when the camera stops answering.
            player.on(window.mpegts.Events.LOADING_COMPLETE, function () {
                say('The camera stopped sending.');
                stop();
            });

            player.attachMediaElement(video);
            player.load();
            watch();

            var playback = video.play();
            if (playback && typeof playback.catch === 'function') {
                playback.catch(function (error) {
                    // Rejected as well when the stream is restarted or stopped.
                    if (error.name === 'NotAllowedError') {
                        say('Press play to start the stream.');
                    }
                });
            }
        }

        if (startButton) {
            startButton.addEventListener('click', function () {
                start(false);
            });
        }

        video.addEventListener('playing', function () {
            if (player && container.getAttribute('data-state') === 'connecting') {
                say(notice);
                setState('playing');
            }
        });

        video.addEventListener('volumechange', function () {
            if (player && !video.muted && !audio && audioOffered) {
                start(true);
            }
        });

        // A player left attached to a <video> that Livewire has morphed away
        // keeps its RTSP session open on the device, so the container is torn
        // down the moment it leaves the document.
        container[DESTROY] = destroy;

        window.addEventListener('beforeunload', destroy);
    }

    function sync() {
        document.querySelectorAll('[data-localkit-camera]').forEach(attach);

        attached = attached.filter(function (container) {
            if (container.isConnected) {
                return true;
            }

            if (typeof container[DESTROY] === 'function') {
                container[DESTROY]();
            }

            return false;
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sync);
    } else {
        sync();
    }

    // The Media section is inside a Filament form, so it arrives and leaves
    // through Livewire DOM morphs rather than page loads - watching the
    // document is the only reliable signal for both.
    if (typeof MutationObserver === 'function') {
        var pending = false;
        var observer = new MutationObserver(function () {
            if (pending) {
                return;
            }

            pending = true;
            window.requestAnimationFrame(function () {
                pending = false;
                sync();
            });
        });

        observer.observe(document.documentElement, { childList: true, subtree: true });
    }

    document.addEventListener('livewire:navigated', sync);
})();
