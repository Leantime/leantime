@extends($layout)

@section('content')

    @include('plugins::partials.pluginheader')

    @displayNotification()

    <div class="maincontent">

        @include('plugins::partials.plugintabs',  ["currentUrl" => "installed"])

        <x-global::layout.content-box>

            @if ($installedPlugins !== [])
                <x-global::elements.section-header as="h2">{{ __('text.installed_plugins') }}</x-global::elements.section-header>
                <ul class="lt-list plugin-list" data-plugin-queue>
                    @foreach ($installedPlugins as $plugin)
                        @include('plugins::partials.manage.installedRow', [
                            'plugin' => $plugin,
                            'problem' => ! empty($pluginProblem) && ($pluginProblem['id'] ?? null) === ($plugin->id ?? 0) ? $pluginProblem : null,
                        ])
                    @endforeach
                </ul>
            @endif

            {{-- Asks the marketplace, so it loads after the page. --}}
            <div hx-get="{{ BASE_URL }}/hx/plugins/manage/available" hx-trigger="load" hx-swap="outerHTML" class="plugin-available">
                <div role="status" class="sr-only">{{ __('label.loading_plugins') }}</div>
                <div aria-hidden="true"><x-global::loadingText type="text" count="1" includeHeadline="false" /></div>
            </div>

        </x-global::layout.content-box>
    </div>
@endsection
