@if ($idleTimeoutMinutes > 0)
    {{-- Shown by idleTimeout.js in the last minute before the person is signed out. --}}
    <div id="lt-idle-warning" class="lt-idle-warning" role="alertdialog" aria-labelledby="lt-idle-warning-text" data-timeout-minutes="{{ $idleTimeoutMinutes }}" hidden>
        <p id="lt-idle-warning-text">{{ __('text.idle_timeout_warning') }}</p>
        <x-global::forms.button contentRole="primary" inputType="button">{{ __('buttons.stay_signed_in') }}</x-global::forms.button>
    </div>
@endif

@if ($poorMansCron && $loggedIn)
    <script>
        // Without a scheduler, open pages start the background jobs: every five minutes, and one
        // page for all of this browser's tabs. The time of the last run is shared between them.
        (function () {
            const interval = 300000;
            const key = "lastCronRun:" + {!! json_encode(BASE_URL, JSON_HEX_TAG | JSON_HEX_AMP) !!}; // Several Leantimes can share an address.
            let lastRunHere = 0; // Also works when the browser has no storage.

            const lastRun = function () {
                let shared = 0;
                try {
                    shared = Number(localStorage.getItem(key)); // Stored as text.
                } catch (e) {}

                // Unreadable, or in the future after a clock change: long ago.
                return Math.max(...[shared, lastRunHere].map(time => time > 0 && time <= Date.now() ? time : 0));
            };

            const runIfDue = function () {
                if (Date.now() - lastRun() < interval) {
                    return;
                }

                // Before the request, so the other tabs see it right away.
                lastRunHere = Date.now();
                try {
                    localStorage.setItem(key, lastRunHere);
                } catch (e) {}

                jQuery.get('{!! BASE_URL !!}/cron/run');
            };

            jQuery(document).ready(function () {
                // A short random wait, so tabs that a browser opens at once don't all find it due.
                setTimeout(function () {
                    runIfDue();
                    setInterval(runIfDue, 60000);
                }, Math.random() * 1500);
            });
        })();
    </script>
@endif

<script src="{!! \Leantime\Core\UI\AssetVersion::distUrl('js/compiled-footer.'.$version.'.min.js', $version) !!}"></script>

@dispatchEvent('beforeBodyClose')
