{{--
    "More plugins": what can be installed. Loaded after the page, because it asks the marketplace.

    $available     {@see \Leantime\Domain\Plugins\Services\PluginList::available()}
    $hasInstalled  Whether there is an "Installed" list above it. Without one the page needs no headings.
    $showPictures  Whether pictures from the marketplace may load.
--}}
@php
    $rows = [...$available['byHand'], ...$available['store']];
@endphp
<div class="plugin-available">
    @if ($rows !== [] || $available['unreadable'] !== [] || ! $available['storeReachable'])
        @if ($hasInstalled)
            <x-global::elements.section-header as="h2" class="plugin-available-title" :description="$available['store'] !== [] ? __('text.plugin_key_how') : null">
                {{ __('headlines.more_plugins') }}
                @if ($available['store'] !== [])
                    <x-slot:actions>@include('plugins::partials.manage.whereIsMyKey')</x-slot:actions>
                @endif
            </x-global::elements.section-header>
        @elseif ($available['store'] !== [])
            <div class="plugin-key-how">
                <span>{{ __('text.plugin_key_how') }}</span>
                @include('plugins::partials.manage.whereIsMyKey')
            </div>
        @endif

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
