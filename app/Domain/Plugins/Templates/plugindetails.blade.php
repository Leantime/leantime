@extends($layout)

{{--
    The window about one plugin of the marketplace: a picture, one sentence, the price for this team
    and one button. The rest waits behind "Read more".

    Everything here comes from the marketplace, so all of it is escaped; the long text keeps its
    paragraphs and lists through escapeMinimal().
--}}
@section('content')
    @php
        $name = trim(html_entity_decode(strip_tags((string) $plugin->name), ENT_QUOTES | ENT_HTML5));
        $pictures = $showPictures && $storeReachable ? $plugin->pictures() : [];
        $firstPicture = (int) (collect($pictures)->search(fn (array $picture) => $picture['first']) ?: 0);
        $release = is_array($plugin->compatibility[0] ?? null) ? $plugin->compatibility[0] : null;
        $changes = $release !== null && is_string($release['changelog'] ?? null) ? trim(html_entity_decode(strip_tags($release['changelog']), ENT_QUOTES | ENT_HTML5)) : '';
        $description = trim((string) $plugin->description);
        if (! $showPictures) {
            $description = (string) preg_replace('#<(img|picture|source|video)\b[^>]*>#i', '', $description);
        }
        $isInstalled = $installedFolder !== null;
        // Without an answer from the marketplace, nothing is known about versions.
        // A bundle has no versions of its own.
        $fits = ! $storeReachable || $isBundle || $plugin->compatibility !== [];
        $current = $prices->isFree ? null : $prices->fitting();
        $showRenewing = ! $isInstalled && ! $prices->isFree && $prices->renewsYearly;
        $hasMore = $description !== '' || $changes !== '' || $showRenewing;
        $manageUrl = BASE_URL.'/plugins/myapps';
    @endphp
    <div class="plugin-window @if ($pictures === []) plugin-window--no-pictures @endif" data-plugin-window>
        <div class="plugin-window-head">
            @include('plugins::partials.picture', ['size' => 40])
            <h1>{{ $name }}</h1>
        </div>

        @if ($pictures !== [])
            <div class="plugin-window-pictures" data-plugin-pictures>
                <div class="plugin-window-frame">
                    @foreach ($pictures as $index => $picture)
                        {{-- Lazy and hidden: only the picture that shows is loaded. --}}
                        <img src="{{ $picture['src'] }}" srcset="{{ $picture['srcset'] }}" sizes="(max-width: 767px) 92vw, 416px" alt="{{ $picture['alt'] }}" data-caption="{{ $picture['caption'] }}"
                            loading="lazy" width="416" height="260" @if ($index !== $firstPicture) hidden @endif data-plugin-picture />
                    @endforeach
                    <x-global::forms.button icon="fa fa-up-right-and-down-left-from-center" contentRole="default" :ariaLabel="__('buttons.plugin_enlarge_picture')" class="plugin-window-enlarge" data-plugin-enlarge />
                </div>
                @if (count($pictures) > 1)
                    <div class="plugin-window-dots" role="group" aria-label="{{ __('label.plugin_pictures') }}">
                        @foreach ($pictures as $index => $picture)
                            <button type="button" aria-label="{{ sprintf(__('label.plugin_picture_number'), $index + 1, count($pictures)) }}" @if ($index === $firstPicture) aria-current="true" @endif data-plugin-dot></button>
                        @endforeach
                    </div>
                @endif

                <dialog class="plugin-lightbox" aria-label="{{ $name }}" data-plugin-lightbox>
                    <button type="button" class="plugin-lightbox-close" aria-label="{{ __('buttons.close') }}" data-plugin-lightbox-close><i class="fa fa-xmark" aria-hidden="true"></i></button>
                    <img src="data:," alt="" data-plugin-lightbox-picture />
                    <div class="plugin-lightbox-bar">
                        @if (count($pictures) > 1)
                            <button type="button" aria-label="{{ __('buttons.plugin_previous_picture') }}" data-plugin-lightbox-step="-1"><i class="fa fa-chevron-left" aria-hidden="true"></i></button>
                        @endif
                        <span class="plugin-lightbox-text" aria-live="polite">
                            <span data-plugin-lightbox-caption></span>
                            @if (count($pictures) > 1)
                                <span class="plugin-lightbox-position" data-plugin-lightbox-position data-text="{{ __('label.plugin_picture_position') }}"></span>
                            @endif
                        </span>
                        @if (count($pictures) > 1)
                            <button type="button" aria-label="{{ __('buttons.plugin_next_picture') }}" data-plugin-lightbox-step="1"><i class="fa fa-chevron-right" aria-hidden="true"></i></button>
                        @endif
                    </div>
                </dialog>
            </div>
        @endif

        <div class="plugin-window-text">
            <p>{{ $sentence }}</p>
            @if (! $storeReachable)
                <p class="plugin-window-muted" role="status">{{ __('text.plugin_store_away') }}</p>
            @endif
            @if ($hasMore)
                <button type="button" class="plugin-window-link" aria-expanded="false" aria-controls="pluginWindowMore" data-plugin-more data-other-text="{{ __('buttons.read_less') }}">{{ __('buttons.read_more') }}</button>
            @endif
        </div>

        @if ($hasMore)
            <div class="plugin-window-more" id="pluginWindowMore" hidden>
                @if ($description !== '')
                    <div class="plugin-window-description mce-content-body">{!! \Leantime\Domain\Plugins\Models\MarketplacePlugin::onlyWebAddresses($tpl->escapeMinimal($description)) !!}</div>
                @endif
                @if ($changes !== '' || $showRenewing)
                    <div>
                        @if ($changes !== '')
                            <x-global::elements.section-header as="h2">{{ sprintf(__('headlines.plugin_whats_new'), ltrim((string) ($release['version_number'] ?? ''), 'v')) }}</x-global::elements.section-header>
                            <p>{!! nl2br(e($changes)) !!}</p>
                        @endif
                        @if ($showRenewing)
                            <x-global::elements.section-header as="h2">{{ __('headlines.plugin_renewing') }}</x-global::elements.section-header>
                            <p>{{ __('text.plugin_renewing') }}</p>
                        @endif
                    </div>
                @endif
            </div>
        @endif

        <div class="plugin-window-buy">
            @if ($isInstalled)
                <p>{{ __('text.plugin_you_have_it') }} <a href="{{ $manageUrl }}{{ $installsInManage ? '#plugin-'.$installedFolder : '' }}" class="plugin-window-link">{{ __('links.plugin_see_in_manage') }}</a></p>
            @elseif ($pluginsReadOnly ?? false)
                {{-- Nobody can install it here, so there is no price and no way to buy it. --}}
                <p>{{ __('text.plugins_read_only') }}</p>
            @elseif ($storeReachable)
                @if ($prices->isFree)
                    <div class="plugin-window-price">{{ __('text.plugin_price_free') }}</div>
                @elseif ($prices->sizes !== [])
                    <div data-plugin-prices>
                        <div class="plugin-window-price" data-plugin-price aria-live="polite">{{ $current['price'] ?? '' }}</div>
                        <div class="plugin-window-muted">
                            <span data-plugin-for data-text="{{ __('text.plugin_price_for_people') }}">{{ $current !== null ? sprintf(__('text.plugin_price_for_people'), $current['people']) : __('text.plugin_price_in_store') }}</span>
                            @if (count($prices->sizes) > 1 || $current === null)
                                <x-global::actions.dropdown variant="panel" as="span" class="plugin-window-sizes" floating keyboard :label="e(__('buttons.plugin_other_sizes'))">
                                    <div class="plugin-window-people">{{ $people === 1 ? __('text.plugin_your_one_person') : sprintf(__('text.plugin_your_people'), $people) }}</div>
                                    @foreach ($prices->sizes as $size)
                                        <button type="button" class="plugin-window-size" @if ($size['tooSmall']) disabled @endif @if ($size['fits']) aria-current="true" @endif
                                            data-plugin-size="{{ $size['people'] }}" data-price="{{ $size['price'] }}">
                                            <span>{{ sprintf(__('label.plugin_size'), $size['people']) }}
                                                @if ($size['tooSmall'])
                                                    <small>{{ sprintf(__('label.plugin_size_too_small'), $people) }}</small>
                                                @elseif ($size['fits'])
                                                    <small>{{ __('label.plugin_size_fits') }}</small>
                                                @endif
                                            </span>
                                            <span class="plugin-window-size-price">{{ $size['price'] }}</span>
                                        </button>
                                    @endforeach
                                </x-global::actions.dropdown>
                            @endif
                        </div>
                    </div>
                @endif

                @if (! $fits)
                    <p>{{ sprintf(__('text.plugin_none_fits'), $appVersion) }}</p>
                @elseif ($storeUrl === '')
                    <p>{{ __('text.plugin_not_for_sale') }}</p>
                @else
                    <x-global::forms.button tag="a" contentRole="primary" :link="$current['url'] ?? $storeUrl" target="_blank" rel="noopener noreferrer" data-plugin-store>{{ __('buttons.get_plugin_in_store') }}</x-global::forms.button>
                @endif

                @if ($fits)
                    <div class="plugin-window-have">
                        {{ __('text.plugin_already_bought') }}
                        @if ($installsInManage || $isBundle)
                            {{-- A bundle has nothing to install: its key goes next to each plugin. --}}
                            <a href="{{ $manageUrl }}{{ $isBundle ? '' : '#plugin-'.$plugin->identifier }}" class="plugin-window-link">{{ __('links.plugin_install_it') }}</a>
                        @else
                            <button type="button" class="plugin-window-link" aria-expanded="false" aria-controls="pluginWindowInstall" data-plugin-install>{{ __('links.plugin_install_it') }}</button>
                            <div id="pluginWindowInstall" class="plugin-window-install" hidden>
                                @include('plugins::partials.installForm')
                            </div>
                        @endif
                    </div>
                @endif
            @endif
        </div>
    </div>
@endsection
