@extends($layout)

@section('content')

    @include('plugins::partials.pluginheader')

    @displayNotification()

    <div class="maincontent">

        @include('plugins::partials.plugintabs',  ["currentUrl" => "installed"])

        <x-global::layout.content-box>

            @if ($pluginsReadOnly)
                <x-global::feedback.alert class="tw-mb-m">{{ __('text.plugins_read_only') }}</x-global::feedback.alert>
            @endif

            @if (! $pluginsReadOnly)
                @include('plugins::partials.manage.bundle')
            @endif

            {{-- Without plugins it is there but hidden: pluginsController.js moves the first one in. --}}
            <div class="plugin-installed-section" data-plugin-installed-section @if ($installedPlugins === []) hidden @endif>
                <x-global::elements.section-header as="h2">
                    {{ __('text.installed_plugins') }}
                    @if (! $pluginsReadOnly)
                        {{-- Shown when two or more plugins were installed and never turned on. --}}
                        <x-slot:actions>
                            <x-global::forms.button contentRole="default" inputType="button" hidden data-plugin-turn-on-all
                                :data-label="__('buttons.turn_on_all')" :data-running="__('text.plugin_turning_on')">{{ __('buttons.turn_on_all') }}</x-global::forms.button>
                        </x-slot:actions>
                    @endif
                </x-global::elements.section-header>
                {{-- How "Turn on all" went. --}}
                <div class="plugin-turn-on-done" role="status" tabindex="-1" data-plugin-turn-on-done data-text="{{ __('text.plugins_turned_on_of') }}" data-still-off="{{ __('text.plugins_still_off') }}" data-not-turned-on="{{ __('text.plugins_not_turned_on') }}" data-broke="{{ __('text.plugin_broke_page') }}" data-failed="{{ __('text.plugin_no_answer') }}"></div>
                <ul class="lt-list plugin-list" data-plugin-queue>
                    @foreach ($installedPlugins as $plugin)
                        @include('plugins::partials.manage.installedRow', [
                            'plugin' => $plugin,
                            'problem' => ! empty($pluginProblem) && ($pluginProblem['id'] ?? null) === ($plugin->id ?? 0) ? $pluginProblem : null,
                        ])
                    @endforeach
                </ul>
            </div>

            {{-- Asks the marketplace, so it loads after the page. --}}
            @if (! $pluginsReadOnly)
                <div hx-get="{{ BASE_URL }}/hx/plugins/manage/available" hx-trigger="load" hx-swap="outerHTML" class="plugin-available">
                    <div data-plugin-loading>
                        <div role="status" class="sr-only">{{ __('label.loading_plugins') }}</div>
                        <div aria-hidden="true"><x-global::loadingText type="text" count="1" includeHeadline="false" /></div>
                    </div>
                    {{-- Shown by pluginsController.js when the list doesn't come. --}}
                    <div data-plugin-load-failed hidden>
                        <x-global::elements.empty-state icon="fa fa-triangle-exclamation" role="alert" :description="__('text.plugin_list_failed')">
                            <x-slot:actions>
                                <x-global::forms.button contentRole="secondary" scale="s" inputType="button" hx-get="{{ BASE_URL }}/hx/plugins/manage/available" hx-target="closest .plugin-available"
                                    hx-swap="outerHTML" hx-disabled-elt="this">{{ __('buttons.try_again') }}</x-global::forms.button>
                            </x-slot:actions>
                        </x-global::elements.empty-state>
                    </div>
                </div>
            @elseif ($installedPlugins === [])
                <x-global::elements.empty-state image="undraw_no_data_re_kwbl.svg" titleAs="h2" :title="__('headlines.no_plugins_listed')" />
            @endif

        </x-global::layout.content-box>
    </div>
@endsection
