/*
 * Live camera view for the device detail page.
 *
 * With data-whip the player tries WebRTC first: it starts faster and lags less,
 * but needs a camera that offers it, on a network the browser can reach. If that
 * does not work out, or the picture stands still later on, it switches to the
 * stream described next. Every start of the live view tries WebRTC again, and so
 * does the retry button that takes the talk button's place meanwhile.
 *
 * Otherwise the devices only speak RTSP, which no browser can play, so localkit
 * remuxes the stream to MPEG-TS over plain HTTP (see CameraLiveController) and
 * mpegts.js hands those bytes to Media Source Extensions here. Nothing is
 * transcoded on the way, so what arrives is whatever the camera encoded -
 * usually H.264.
 *
 * Markup contract (resources/views/camera_stream.blade.php):
 *
 *   <div data-localkit-camera data-src="/camera/7/live.ts" data-audio="1" data-state="idle"
 *        [data-whip="/camera/7/whip" data-csrf="…"]>
 *     <video data-localkit-camera-video hidden></video>
 *     <button data-localkit-camera-start>…</button>
 *     [<button data-localkit-camera-talk><span data-localkit-camera-talk-label></span></button>
 *      <button data-localkit-camera-retry>…</button>]
 *     <span data-localkit-camera-status></span>
 *   </div>
 *
 * data-state is idle | connecting | playing and is what the stylesheet keys
 * the LIVE badge off, so the badge cannot show while nothing is streaming.
 *
 * data-rtc is there while WebRTC is in use. Only then is there a way back to the
 * camera, so without it the stylesheet shows the retry button instead of the talk
 * button. The microphone is open only while the talk button is held.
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
    // The same for WebRTC, whose first picture usually takes about a second.
    var RTC_STALL = 5;
    var RTC_START = 6;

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
        var rtc = null;
        var rtcUrl = window.RTCPeerConnection ? container.getAttribute('data-whip') : null;
        var talkButton = container.querySelector('[data-localkit-camera-talk]');
        var retryButton = container.querySelector('[data-localkit-camera-retry]');
        // Set while the talk button is held: {track, wasMuted}, both empty
        // until the browser hands over the microphone.
        var talk = null;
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
            destroyRtc();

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

        function signal(method, url, body) {
            return window.fetch(url, {
                method: method,
                body: body,
                credentials: 'same-origin',
                // Lets the goodbye out while the page is closing.
                keepalive: method === 'DELETE',
                headers: {
                    'Content-Type': 'application/sdp',
                    'X-CSRF-TOKEN': container.getAttribute('data-csrf'),
                },
            });
        }

        function endSession(session) {
            if (session) {
                signal('DELETE', session).catch(function () {});
            }
        }

        function destroyRtc() {
            if (!rtc) {
                return;
            }

            stopTalking();

            var ended = rtc;
            rtc = null;
            container.removeAttribute('data-rtc');
            ended.connection.close();
            endSession(ended.session);
            video.srcObject = null;
        }

        function startTalking() {
            if (!rtc || talk) {
                return;
            }
            // Browsers hide the microphone from pages served over plain HTTP.
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                say('Talking needs HTTPS - open this page over https.');
                return;
            }

            var current = { track: null, wasMuted: video.muted };
            var sender = rtc.sender;
            talk = current;
            say('');

            navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
            })
                .then(function (stream) {
                    var track = stream.getAudioTracks()[0];

                    if (talk !== current) {
                        // Let go while the browser was still asking.
                        track.stop();
                        return;
                    }
                    current.track = track;

                    return sender.replaceTrack(track).then(function () {
                        if (talk !== current) {
                            return;
                        }
                        // The camera hears its own speaker and would echo it back.
                        video.muted = true;
                        showTalking(true);
                    });
                })
                .catch(function (error) {
                    if (talk !== current) {
                        return;
                    }
                    stopTalking();
                    say(error.name === 'NotAllowedError'
                        ? 'The browser does not allow using the microphone.'
                        : 'No microphone available (' + error.name + ').');
                });
        }

        function stopTalking() {
            if (!talk) {
                return;
            }

            var ended = talk;
            talk = null;

            if (ended.track) {
                ended.track.stop();
                // Rejected once the connection is closed, which ends it too.
                rtc.sender.replaceTrack(null).catch(function () {});
                video.muted = ended.wasMuted;
            }
            showTalking(false);
        }

        function showTalking(talking) {
            talkButton.toggleAttribute('data-talking', talking);
            talkButton.setAttribute('aria-pressed', talking ? 'true' : 'false');
            talkButton.querySelector('[data-localkit-camera-talk-label]').textContent = talking ? 'Talking…' : 'Hold to talk';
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

        function play() {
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

        function connecting() {
            say('Connecting to camera…');

            if (startButton) {
                startButton.hidden = true;
            }
            video.hidden = false;
            setState('connecting');
        }

        // The device wants all candidates in the offer. Without STUN servers
        // they are there at once.
        function gathered(connection) {
            return new Promise(function (resolve) {
                if (connection.iceGatheringState === 'complete') {
                    resolve();
                    return;
                }
                connection.addEventListener('icegatheringstatechange', function () {
                    if (connection.iceGatheringState === 'complete') {
                        resolve();
                    }
                });
                window.setTimeout(resolve, 1000);
            });
        }

        function startRtc() {
            destroy();
            audio = false;
            notice = '';
            connecting();

            var connection = new RTCPeerConnection({ bundlePolicy: 'max-bundle' });
            var current = { connection: connection, session: null, sender: null };
            var stream = new MediaStream();
            rtc = current;
            container.setAttribute('data-rtc', '');

            function fallBack() {
                if (rtc !== current) {
                    return;
                }
                // Gives the sound back first, start() has to know about it.
                stopTalking();
                start(audioOffered && !video.muted);
            }

            connection.addTransceiver('video', { direction: 'recvonly' });
            // sendrecv on every device: it always answers with both directions,
            // which the browser rejects otherwise. Nothing is sent until someone
            // talks.
            current.sender = connection.addTransceiver('audio', { direction: 'sendrecv' }).sender;
            connection.addEventListener('track', function (event) {
                stream.addTrack(event.track);
            });
            connection.addEventListener('connectionstatechange', function () {
                if (connection.connectionState === 'failed') {
                    fallBack();
                }
            });

            video.playbackRate = 1;
            video.srcObject = stream;

            connection.createOffer()
                .then(function (offer) {
                    return connection.setLocalDescription(offer);
                })
                .then(function () {
                    return gathered(connection);
                })
                .then(function () {
                    return signal('POST', rtcUrl, connection.localDescription.sdp);
                })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    current.session = response.headers.get('Location');
                    return response.text();
                })
                .then(function (answer) {
                    if (rtc !== current) {
                        // Stopped while the camera was still answering.
                        endSession(current.session);
                        return;
                    }
                    return connection.setRemoteDescription({ type: 'answer', sdp: answer });
                })
                .catch(fallBack);

            play();
            watchRtc(fallBack);
        }

        function watchRtc(fallBack) {
            var frames = 0;
            var movedAt = Date.now();

            watchdog = window.setInterval(function () {
                // Decoded frames, not currentTime: that keeps running on sound.
                var now = video.getVideoPlaybackQuality().totalVideoFrames;

                if (video.paused || document.hidden || now !== frames) {
                    frames = now;
                    movedAt = Date.now();
                } else if (Date.now() - movedAt > (frames > 0 ? RTC_STALL : RTC_START) * 1000) {
                    fallBack();
                }
            }, 250);
        }

        function start(withAudio, message) {
            if (!window.mpegts || !window.mpegts.isSupported()) {
                stop();
                say('Live view needs Media Source Extensions - try Chrome, Edge or Firefox on desktop or Android.');
                if (startButton) {
                    // WebRTC does without them, so it may be tried again.
                    startButton.disabled = !rtcUrl;
                }
                return;
            }

            destroy();
            audio = withAudio;
            notice = message;
            connecting();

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
            play();
        }

        if (startButton) {
            startButton.addEventListener('click', function () {
                if (rtcUrl) {
                    startRtc();
                } else {
                    start(false);
                }
            });
        }

        if (retryButton) {
            // Nothing to try again in a browser without WebRTC.
            retryButton.hidden = !rtcUrl;
            retryButton.addEventListener('click', startRtc);
        }

        if (talkButton) {
            talkButton.addEventListener('pointerdown', function (event) {
                if (event.button === 0) {
                    // Keeps the release coming here when the finger slides off.
                    talkButton.setPointerCapture(event.pointerId);
                    startTalking();
                }
            });
            // Also follows pointerup and pointercancel.
            talkButton.addEventListener('lostpointercapture', stopTalking);
            talkButton.addEventListener('keydown', function (event) {
                if (event.key === ' ' || event.key === 'Enter') {
                    event.preventDefault();
                    if (!event.repeat) {
                        startTalking();
                    }
                }
            });
            talkButton.addEventListener('keyup', stopTalking);
            talkButton.addEventListener('blur', stopTalking);
            talkButton.addEventListener('contextmenu', function (event) {
                event.preventDefault();
            });
        }

        video.addEventListener('playing', function () {
            if ((player || rtc) && container.getAttribute('data-state') === 'connecting') {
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
        // Never leave the microphone open in a window nobody looks at.
        window.addEventListener('blur', stopTalking);
        document.addEventListener('visibilitychange', stopTalking);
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
