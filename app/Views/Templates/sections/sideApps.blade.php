{{--
    The side apps: an icon rail on the right edge of the screen and the panel an app opens in,
    both columns of the shell row (left menu | page content | panel | rail).

    Apps come from SideAppRegistry (core domains and plugins register them). Nothing is rendered
    when the user has no apps. The panel body is mounted by sideApps.js from the rail button's
    data attributes, also for the app that is already open on page load.

    Variables (Views\Composers\App): $sideApps, $openSideApp (SideApp|null), $sideAppWidth (px).
--}}
@if (! empty($sideApps))
    <aside
        class="lt-sideapp-panel"
        id="lt-sideapp-panel"
        aria-labelledby="lt-sideapp-title"
        style="--lt-sideapp-w: {{ $sideAppWidth }}px"
        data-open="{{ $openSideApp?->id }}"
        @if (empty($openSideApp)) hidden @endif
    >
        <div
            class="lt-sideapp-resizer"
            role="separator"
            tabindex="0"
            aria-orientation="vertical"
            aria-label="{{ __('label.resize_sidebar') }}"
            aria-valuenow="{{ $sideAppWidth }}"
            aria-valuemin="{{ \Leantime\Views\Composers\App::SIDE_APP_MIN_WIDTH }}"
            aria-valuemax="{{ \Leantime\Views\Composers\App::SIDE_APP_MAX_WIDTH }}"
        ></div>

        <header class="lt-sideapp-header">
            <h2 class="lt-sideapp-title" id="lt-sideapp-title">{{ ! empty($openSideApp) ? __($openSideApp->title) : '' }}</h2>
            @foreach ($sideApps as $sideApp)
                @if (! empty($sideApp->href))
                    <x-global::forms.button
                        tag="a"
                        contentRole="link"
                        class="lt-sideapp-link"
                        icon="fa-solid fa-arrow-up-right-from-square"
                        :ariaLabel="__('label.open_full_page')"
                        :link="BASE_URL.$sideApp->href"
                        :data-sideapp-link="$sideApp->id"
                        :hidden="$openSideApp?->id !== $sideApp->id"
                    />
                @endif
            @endforeach
            <x-global::forms.button contentRole="link" class="lt-sideapp-close" icon="fa-solid fa-xmark" :ariaLabel="__('buttons.close')" />
        </header>

        <div class="lt-sideapp-body"></div>

        <template id="lt-sideapp-loader">
            <x-global::loadingText type="text" count="3" includeHeadline="true" />
        </template>
    </aside>

    <nav class="lt-sideapp-rail" aria-label="{{ __('label.apps') }}">
        @foreach ($sideApps as $sideApp)
            @php
                $refreshEvents = array_map(
                    fn ($event) => \Leantime\Core\Events\Htmx\HtmxEvents::name($event).' from:document',
                    $sideApp->refreshOn
                );
            @endphp
            {{-- raw-html: a round rail icon with the left menu's measurements; it can also be an image --}}
            <button
                type="button"
                class="lt-sideapp-button @if ($openSideApp?->id === $sideApp->id) active @endif"
                data-sideapp="{{ $sideApp->id }}"
                data-title="{{ __($sideApp->title) }}"
                data-url="{{ rtrim(BASE_URL, '/') }}/hx/{{ trim($sideApp->endpoint, '/') }}"
                data-trigger="{{ implode(', ', array_merge(['load'], $refreshEvents)) }}"
                aria-pressed="{{ $openSideApp?->id === $sideApp->id ? 'true' : 'false' }}"
                aria-controls="lt-sideapp-panel"
                aria-label="{{ __($sideApp->title) }}"
                data-tippy-content="{{ __($sideApp->title) }}"
                data-tippy-placement="left"
            >@if ($sideApp->hasImageIcon())<img src="{{ BASE_URL }}{{ $sideApp->icon }}" alt="" />@else<i class="{{ $sideApp->icon }}" aria-hidden="true"></i>@endif</button>
        @endforeach
    </nav>
@endif
