{{--
    The marketplace didn't answer. Takes the place of the plugin list, the header's plugin panel and
    a plugin's details.

    $retryUrl  The htmx address to ask again; its answer replaces this message. Without it (the
               details window) there is no button.
--}}
<div class="tw-w-full" data-marketplace-unreachable>
    <x-global::elements.empty-state icon="fa fa-store-slash" role="status">
        {{ __('notification.marketplace_unreachable') }}
        @dispatchFilter('problemHelp', '', ['problem' => 'marketplace-unreachable'])
        @if (! empty($retryUrl))
            <x-slot:actions>
                <x-global::forms.button contentRole="secondary" scale="s" hx-get="{{ $retryUrl }}" hx-target="closest [data-marketplace-unreachable]"
                    hx-swap="outerHTML" hx-disabled-elt="this">{{ __('buttons.try_again') }}</x-global::forms.button>
            </x-slot:actions>
        @endif
    </x-global::elements.empty-state>
</div>
