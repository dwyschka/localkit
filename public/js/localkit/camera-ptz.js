/*
 * Pan controls for cameras with a motor (devices implementing HasPtz).
 *
 * Each button posts one command to localkit (CameraPtzController), which
 * relays it to raptor's `rptz -s` on the device. Nothing is held here: rptz is
 * stateless and the motor's position belongs to the vendor's ctrl daemon.
 *
 * Markup contract (resources/views/camera_stream.blade.php):
 *
 *   <div data-localkit-ptz data-url="/camera/7/ptz" data-csrf="…">
 *     <button data-localkit-ptz-cmd="left">…</button>
 *     <span data-localkit-ptz-status></span>
 *   </div>
 *
 * A plain fetch rather than a Livewire action on purpose: a Livewire round
 * trip morphs the form and would tear down the live view while panning.
 *
 * "Sent", not "moved": ctrl answers the vendor's agora client, not rptz, so a
 * successful response only means the message reached the device.
 */
(function () {
    'use strict';

    var ATTACHED = '__localkitPtzAttached';

    function attach(container) {
        if (container[ATTACHED]) {
            return;
        }
        container[ATTACHED] = true;

        var url = container.getAttribute('data-url');
        var csrf = container.getAttribute('data-csrf');
        var status = container.querySelector('[data-localkit-ptz-status]');
        var buttons = container.querySelectorAll('[data-localkit-ptz-cmd]');
        var busy = false;

        function say(message) {
            if (status) {
                status.textContent = message || '';
            }
        }

        function setBusy(value) {
            busy = value;
            buttons.forEach(function (button) {
                button.disabled = value;
            });
        }

        // One request at a time: rptz serves one connection after the other
        // anyway, and queued clicks would keep the camera turning long after
        // the user stopped clicking.
        function send(cmd) {
            if (busy) {
                return;
            }
            setBusy(true);
            say('');

            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ cmd: cmd }),
            })
                .then(function (response) {
                    return response.json().catch(function () {
                        return {};
                    }).then(function (body) {
                        if (!response.ok || !body.ok) {
                            throw new Error(body.error || body.message || ('HTTP ' + response.status));
                        }
                    });
                })
                .catch(function (error) {
                    say('Pan command failed: ' + error.message);
                })
                .then(function () {
                    setBusy(false);
                });
        }

        buttons.forEach(function (button) {
            button.addEventListener('click', function () {
                send(button.getAttribute('data-localkit-ptz-cmd'));
            });
        });
    }

    function sync() {
        document.querySelectorAll('[data-localkit-ptz]').forEach(attach);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sync);
    } else {
        sync();
    }

    // Same as camera-stream.js: the controls arrive through Livewire morphs.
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
