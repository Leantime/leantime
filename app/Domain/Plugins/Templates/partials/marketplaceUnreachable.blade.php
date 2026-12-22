{{-- The marketplace didn't answer. Takes the place of the plugin list, the header's plugin panel and a plugin's details. --}}
<div class="tw-w-full">
    <x-global::elements.empty-state icon="fa fa-store-slash" role="status">
        {{ __('notification.marketplace_unreachable') }}
        <x-slot:actions>
            <x-global::forms.button contentRole="secondary" scale="s" onclick="window.location.reload()">{{ __('buttons.try_again') }}</x-global::forms.button>
        </x-slot:actions>
    </x-global::elements.empty-state>
</div>
