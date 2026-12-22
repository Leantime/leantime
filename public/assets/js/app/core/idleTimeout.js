/**
 * Sign out when idle (company setting; the server enforces it, see Core\Auth\IdleTimeout).
 *
 * pageBottom.blade.php renders #lt-idle-warning only when the setting is on. This script tells the
 * server when the person really does something on a page that stays open, warns in the last minute
 * and signs out at the end. Tabs share the time of the last activity through localStorage, so
 * working in one tab keeps the others signed in.
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'lt-last-activity';
    var HEARTBEAT_EVERY = 30 * 1000;
    var WARN_BEFORE = 60 * 1000;

    function start() {
        var warning = document.getElementById('lt-idle-warning');
        if (!warning) {
            return;
        }

        var timeout = parseInt(warning.dataset.timeoutMinutes, 10) * 60 * 1000;
        var baseUrl = document.querySelector('meta[name="identifier-URL"]').content;
        // The server counts from when the page was requested, so don't start any later than that.
        var lastActivity = performance.timeOrigin || Date.now();
        var lastHeartbeat = lastActivity;
        var heartbeatTimer = null;
        var pointerPosition = null;
        var leaving = false;
        var askingServer = false;

        function leaveTo(path) {
            if (leaving) {
                return;
            }
            leaving = true;
            window.location.href = baseUrl + path;
        }

        function share() {
            try {
                localStorage.setItem(STORAGE_KEY, String(lastActivity));
            } catch (e) {}
        }

        function idleFor() {
            try {
                lastActivity = Math.max(lastActivity, parseInt(localStorage.getItem(STORAGE_KEY), 10) || 0);
            } catch (e) {}

            return Date.now() - lastActivity;
        }

        function sendHeartbeat() {
            heartbeatTimer = null;
            lastHeartbeat = Date.now();
            fetch(baseUrl + '/auth/keepAlive', {
                method: 'POST',
                ltBackground: true, // not a change that a dialog has to refresh the page for (modals.js)
                credentials: 'include',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            }).then(function (response) {
                // The session already ended on the server.
                if (response.redirected && response.url.indexOf('/auth/login') !== -1) {
                    leaveTo('/auth/login?signedOut=idle');
                }
            }).catch(function () {
                // Offline: try again on the next activity.
                lastHeartbeat = 0;
            });
        }

        // The time is up as far as this page knows. The setting may have changed since it loaded, so
        // the server has the last word; asking doesn't count as activity.
        function confirmExpiry() {
            if (askingServer || leaving) {
                return;
            }
            askingServer = true;
            fetch(baseUrl + '/auth/keepAlive', {
                credentials: 'include',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).then(function (response) {
                if (response.redirected) {
                    return null;
                }
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }

                return response.json();
            }).then(function (state) {
                askingServer = false;
                if (!state) {
                    leaveTo('/auth/login?signedOut=idle');

                    return;
                }
                timeout = state.timeoutMinutes > 0 ? state.timeoutMinutes * 60 * 1000 : Infinity;
                lastActivity = Math.max(lastActivity, Date.now() - state.idleSeconds * 1000);
                share();
                if (idleFor() >= timeout) {
                    leaveTo('/auth/logout?reason=idle');
                } else {
                    check();
                }
            }).catch(function () {
                // Not confirmed (offline, server error): the next check asks again. The server ends
                // an expired session by itself.
                askingServer = false;
            });
        }

        function onActivity(event) {
            // Only real input counts, not clicks made by scripts.
            if (!event.isTrusted) {
                return;
            }
            // After sleep the first input can come before the timer: too late is too late.
            if (check() === 'expired') {
                return;
            }

            lastActivity = Date.now();
            share();
            warning.hidden = true;

            if (heartbeatTimer === null) {
                heartbeatTimer = setTimeout(sendHeartbeat, Math.max(0, lastHeartbeat + HEARTBEAT_EVERY - Date.now()));
            }
        }

        function onPointerMove(event) {
            // Browsers also fire this without a movement, when the page changes under the pointer.
            var position = event.screenX + ',' + event.screenY;
            var moved = pointerPosition !== null && pointerPosition !== position;
            pointerPosition = position;
            if (moved) {
                onActivity(event);
            }
        }

        function check() {
            var idle = idleFor();
            if (idle >= timeout) {
                confirmExpiry();

                return 'expired';
            }
            warning.hidden = idle < timeout - WARN_BEFORE;

            return 'active';
        }

        share();
        // click: screen readers can press a button without a pointer or key event.
        ['pointerdown', 'click', 'keydown', 'wheel', 'touchstart'].forEach(function (type) {
            document.addEventListener(type, onActivity, { capture: true, passive: true });
        });
        document.addEventListener('pointermove', onPointerMove, { capture: true, passive: true });
        document.addEventListener('visibilitychange', check);
        setInterval(check, 5000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
