@if ($idleTimeoutMinutes > 0)
    {{-- Shown by idleTimeout.js in the last minute before the person is signed out. --}}
    <div id="lt-idle-warning" class="lt-idle-warning" role="alertdialog" aria-labelledby="lt-idle-warning-text" data-timeout-minutes="{{ $idleTimeoutMinutes }}" hidden>
        <p id="lt-idle-warning-text">{{ __('text.idle_timeout_warning') }}</p>
        <x-global::forms.button contentRole="primary" inputType="button">{{ __('buttons.stay_signed_in') }}</x-global::forms.button>
    </div>
@endif

@if ($poorMansCron && $loggedIn)
    <script>

        jQuery(document).ready(function() {

            let now = Date.now();
            let lastCronExecution = localStorage.getItem("lastCronRun");

            if(Number.isInteger(lastCronExecution)){

                var difference = Math.floor((now - lastCronExecution) / 1000);
                if(difference > 300) {
                    jQuery.get('{!! BASE_URL !!}/cron/run');
                    localStorage.setItem("lastCronRun", Date.now());
                }

            }else{
                jQuery.get('{!! BASE_URL !!}/cron/run');
                localStorage.setItem("lastCronRun", Date.now());
            }

            //1 min time to run cron
            setInterval(function(){
                jQuery.get('{!! BASE_URL !!}/cron/run');
                localStorage.setItem("lastCronRun", Date.now());
            }, 300000);
        });

    </script>
@endif

<script src="{!! BASE_URL !!}/dist/js/compiled-footer.{!! $version !!}.min.js"></script>

@dispatchEvent('beforeBodyClose')
