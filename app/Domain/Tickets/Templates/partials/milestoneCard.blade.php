@props([
    'milestone' => null,
    'noText' => false,
    'percentDone' => 0,
    'progressColor' => 'default'
 ])

<x-tickets::milestone-card :title="$milestone->headline" :href="BASE_URL.'/tickets/showKanban?milestone='.$milestone->id">
    <x-slot:progress>
        @fragment('progress')
            <x-tickets::milestone-progress :due="$milestone->editTo" :percentDone="$percentDone" :color="$progressColor" :noText="! ($noText === false || $noText === null)" />

            <script>
                // Idempotent init — a bare tippy('[data-tippy-content]') here re-instanced
                // every tooltip on the page each time a milestone card rendered (flashing
                // + duplicate header tooltips). initTooltips skips already-instanced els.
                window.leantime?.initTooltips?.();
            </script>
        @endfragment
    </x-slot:progress>
</x-tickets::milestone-card>
