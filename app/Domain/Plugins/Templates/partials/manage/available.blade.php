{{--
    What can be installed: "Bought a bundle?" and the list, "Install plugins", or "More plugins" below an
    "Installed" list. Loaded after the page, because it asks the marketplace.

    $available     {@see \Leantime\Domain\Plugins\Services\PluginList::available()}
    $hasInstalled  Whether there is an "Installed" list above it.
    $showPictures  Whether pictures from the marketplace may load.
--}}
@php
    $rows = [...$available['byHand'], ...$available['store']];
    $hasBundleBox = count($available['store']) > 1;
@endphp
<div class="plugin-available">
    @if ($rows !== [] || $available['unreadable'] !== [] || ! $available['storeReachable'])
        @if ($hasBundleBox)
            @include('plugins::partials.manage.bundle')
        @endif

        <x-global::elements.section-header as="h2" class="plugin-section-title" :description="$available['store'] !== [] ? __('text.plugin_key_how') : null">
            <span data-plugin-available-title data-more="{{ __('headlines.more_plugins') }}">{{ $hasInstalled ? __('headlines.more_plugins') : __('headlines.install_plugins') }}</span>
            @if ($available['store'] !== [])
                {{-- One is enough: while the bundle's box is there, it has the tip. --}}
                <x-slot:actions><span data-plugin-where @if ($hasBundleBox) hidden @endif>@include('plugins::partials.manage.whereIsMyKey')</span></x-slot:actions>
            @endif
        </x-global::elements.section-header>

        {{-- Only someone who added a plugin by hand can have something here that Leantime can't read. --}}
        @if ($available['unreadable'] !== [])
            <x-global::feedback.alert tone="warning" class="tw-mb-m">{{ sprintf(__('text.plugin_folder_unreadable'), implode(', ', $available['unreadable'])) }}</x-global::feedback.alert>
        @endif

        @if ($rows !== [])
            <ul class="lt-list plugin-list" data-plugin-queue>
                @foreach ($rows as $plugin)
                    @include('plugins::partials.manage.availableRow', ['plugin' => $plugin])
                @endforeach
            </ul>
        @endif

        @if (! $available['storeReachable'])
            @include('plugins::partials.marketplaceUnreachable', ['retryUrl' => BASE_URL.'/hx/plugins/manage/available', 'retryTarget' => 'closest .plugin-available'])
        @endif
    @elseif (! $hasInstalled)
        <x-global::elements.empty-state image="undraw_no_data_re_kwbl.svg" titleAs="h2" :title="__('headlines.no_plugins_listed')" :description="__('text.no_plugins_listed')" />
    @endif
</div>
