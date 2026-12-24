{{--
    The help guide in the bottom-right corner (HelpGuide service + composer, Help/Js/helpGuide.js,
    css/components/helpGuide.css). Views: page (the next step, with "Show me") and plugin tabs.
    One thing asks for attention at a time.
--}}
@if ($guide)
    @php
        $gs = $guide['gettingStarted'];
        $page = $guide['page'];
        $pluginTabs = $guide['sections']['tabs'];
        $pluginRows = $guide['sections']['rows'];
        $onMyWork = $guide['onMyWork'];
        // Getting started shows on My Work only: the ring on the button and "More to try".
        $showGettingStarted = $gs !== null && $onMyWork;
        $showRing = $showGettingStarted && $gs['stage'] === 'steps';
        $hasTabs = count($pluginTabs) > 0;
        $ringDone = $gs === null ? 0 : $gs['done'];
        $stepsCount = $gs === null ? '' : sprintf(__('help.guide.count'), $gs['done'], $gs['total']);
        $guideData = [
            'page' => $page['key'] ?? null,
            'pageIsNew' => $guide['pageIsNew'],
            'route' => $guide['route'],
            'autoOpen' => $guide['autoOpen'],
            'dot' => $guide['dot'],
            'autoTick' => $page['autoTick'] ?? [],
            'coach' => $guide['coach'] ? [
                'text' => __('help.guide.coach.text'),
                'selector' => '#yourToDoContainer [data-lt-add-toggle]',
                'first' => true,
            ] : null,
            'openAfterTodo' => $guide['openAfterTodo'],
            'closeLabel' => __('help.guide.close'),
            'doneLabel' => __('help.guide.done'),
            'announceOpened' => __('help.guide.announce_opened'),
            'announceDone' => __('help.guide.announce_done'),
            'launchFormat' => __('help.guide.getting_started').' · '.__('help.guide.count'),
        ];
    @endphp

    <div id="lt-help-guide"
         class="lt-help-guide{{ $guide['open'] ? ' is-open' : '' }}"
         data-view="{{ $guide['view'] }}">

        <button type="button" class="lt-help-guide__launch" data-lt-guide-open
                aria-expanded="{{ $guide['open'] ? 'true' : 'false' }}" aria-controls="lt-help-guide-card">
            @include('help::partials.helpGuideLeo', ['steps' => $showRing, 'done' => $ringDone, 'total' => $gs['total'] ?? 3])
            <span class="lt-help-guide__launch-text">
                <strong>{{ __('help.guide.help') }}</strong>
                @if ($showRing)
                    <small>{{ __('help.guide.getting_started') }} · {{ $stepsCount }}</small>
                @endif
            </span>
            @if ($guide['dot'])
                <span class="lt-help-guide__dot" data-lt-guide-dot>
                    <span class="sr-only">{{ __('help.guide.new_for_page') }}</span>
                </span>
            @endif
        </button>

        <section id="lt-help-guide-card" class="lt-help-guide__card" tabindex="-1" role="dialog" aria-label="{{ __('help.guide.help') }}">

            <div class="lt-help-guide__bar">
                @if ($hasTabs)
                    <div class="lt-help-guide__tabs" role="tablist">
                        <button type="button" role="tab" id="lt-help-guide-tab-page" aria-controls="lt-help-guide-panel-page" data-lt-guide-view="page">{{ __('help.guide.tab_guide') }}</button>
                        @foreach ($pluginTabs as $tab)
                            <button type="button" role="tab" id="lt-help-guide-tab-tab-{{ $tab['key'] }}" aria-controls="lt-help-guide-panel-tab-{{ $tab['key'] }}" data-lt-guide-view="tab-{{ $tab['key'] }}" @if ($tab['wide']) data-lt-guide-wide @endif
                                    @if ($tab['hint'] !== '') data-tippy-content="{{ $tab['hint'] }}" data-tippy-placement="top" aria-description="{{ $tab['hint'] }}" @endif>
                                @if ($tab['icon'] === 'leo')
                                    @include('help::partials.helpGuideLeo', ['plain' => true])
                                @elseif ($tab['icon'] !== '')
                                    <i class="fa {{ $tab['icon'] }}" aria-hidden="true"></i>
                                @endif
                                {{ $tab['label'] }}
                            </button>
                        @endforeach
                    </div>
                @endif
                <button type="button" class="lt-help-guide__icon" data-lt-guide-close aria-label="{{ __('help.guide.close') }}">
                    <i class="fa fa-chevron-down" aria-hidden="true"></i>
                </button>
            </div>

            {{-- This page: the steps as a checklist with the next one open, or a calm line when all are done. --}}
            <div class="lt-help-guide__view lt-help-guide__page" id="lt-help-guide-panel-page" data-lt-guide-panel="page" @if ($hasTabs) role="tabpanel" aria-labelledby="lt-help-guide-tab-page" @endif>
                @php
                    // Pages without steps (the project overview, plugin pages) and finished pages show it in full.
                    $fitsShown = $page !== null && $page['fits'] !== '' && ($guide['fitsOpen'] || $page['mode'] !== 'checklist');
                @endphp
                @if ($page !== null)
                    @if ($page['mode'] === 'extras')
                        <h2 class="lt-help-guide__title">{{ $gs['total'] === 3 ? __('help.guide.all_done_more') : __('help.guide.done_here') }}</h2>
                        <ul class="lt-help-guide__extras">
                            @foreach ($page['extras'] as $extra)
                                @continue($extra['key'] === 'docs')
                                <li class="{{ $extra['done'] ? 'is-done' : '' }}">
                                    <a href="{{ $extra['href'] }}"
                                       @if ($extra['external']) target="_blank" rel="noopener" @endif
                                       @if ($extra['clickTicked']) data-lt-guide-tick="{{ $extra['key'] }}" @endif>
                                        <span class="lt-help-guide__extra-icon" aria-hidden="true"><i class="fa {{ $extra['icon'] }}"></i></span>
                                        <span class="lt-help-guide__extra-text">
                                            <strong>{{ $extra['label'] }}</strong>
                                            <span>{{ $extra['why'] }}</span>
                                        </span>
                                        @if ($extra['done'])
                                            <span class="lt-help-guide__mark is-done" aria-label="{{ __('help.guide.done') }}"><i class="fa fa-check" aria-hidden="true"></i></span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @elseif ($page['mode'] === 'checklist')
                        <h2 class="lt-help-guide__title">{{ $page['title'] }}</h2>
                        <ol class="lt-help-guide__steps">
                            @foreach ($page['items'] as $index => $item)
                                @php
                                    $isNext = $index === $page['next'];
                                    $isDone = $item['done'] === true;
                                @endphp
                                <li class="lt-help-guide__step{{ $isDone ? ' is-done' : '' }}{{ $isNext ? ' is-next' : '' }}"
                                    @if ($item['live'] !== '') data-lt-guide-live="{{ $item['live'] }}" @endif
                                    @if ($item['tick'] !== '') data-lt-guide-tick-item="{{ $item['tick'] }}" @endif>
                                    <span class="lt-help-guide__mark{{ $isDone ? ' is-done' : '' }}" aria-hidden="true"><i class="fa fa-check"></i></span>
                                    <div class="lt-help-guide__step-body">
                                        <span class="lt-help-guide__step-title">{{ $item['title'] }}@if ($isDone)<span class="sr-only"> ({{ __('help.guide.done') }})</span>@endif</span>
                                        @if ($item['text'] !== '')
                                            <p class="lt-help-guide__step-text">{{ $item['text'] }}</p>
                                        @endif
                                        @if ($item['target'] !== '')
                                            <button type="button" class="lt-help-guide__show"
                                                    data-lt-guide-show="{{ $item['target'] }}"
                                                    @if ($item['source'] !== '') data-lt-guide-source="{{ $item['source'] }}" @endif
                                                    @if (trim($item['targetPoints'], '|') !== '') data-lt-guide-points="{{ $item['targetPoints'] }}" @endif
                                                    @if ($item['emptyTarget'] !== '') data-lt-guide-empty="{{ $item['emptyTarget'] }}" data-lt-guide-empty-point="{{ $item['emptyPoint'] }}" @endif
                                                    @if (trim($item['emptyPoints'], '|') !== '') data-lt-guide-empty-points="{{ $item['emptyPoints'] }}" @endif
                                                    @if ($item['farTarget'] !== '') data-lt-guide-far="{{ $item['farTarget'] }}" data-lt-guide-far-point="{{ $item['farPoint'] }}" @endif
                                                    data-lt-guide-point="{{ $item['point'] }}">{{ __('help.guide.show_me') }}</button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @elseif ($page['mode'] === 'done')
                        <h2 class="lt-help-guide__title">{{ $page['title'] }}</h2>
                        <p class="lt-help-guide__lead">{{ __('help.guide.done_here') }}</p>
                    @else
                        <h2 class="lt-help-guide__title">{{ $page['title'] }}</h2>
                        @if ($page['lead'] !== '')
                            <p class="lt-help-guide__lead">{{ $page['lead'] }}</p>
                        @endif
                        @if (! empty($page['items']))
                            <ul class="lt-help-guide__items">
                                @foreach ($page['items'] as $item)
                                    <li class="lt-help-guide__item">
                                        @if ($item['href'] !== '')
                                            <a href="{{ $item['href'] }}"><span class="lt-help-guide__item-title">{{ $item['title'] }}</span><span class="lt-help-guide__item-text">{{ $item['text'] }}</span></a>
                                        @else
                                            <span class="lt-help-guide__item-title">{{ $item['title'] }}</span><span class="lt-help-guide__item-text">{{ $item['text'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endif

                    @if ($page['fits'] !== '')
                        <p class="lt-help-guide__fits" id="lt-help-guide-fits" @if (! $fitsShown) hidden @endif><strong>{{ __('help.guide.how_it_fits') }}</strong> {{ $page['fits'] }}</p>
                    @endif

                @else
                    <h2 class="lt-help-guide__title">{{ __('help.guide.no_page.title') }}</h2>
                    <p class="lt-help-guide__lead">{{ __('help.guide.no_page.lead') }}</p>
                @endif

                <div class="lt-help-guide__links lt-help-guide__foot">
                    @if ($page !== null && $page['fits'] !== '' && (! $fitsShown || $page['mode'] === 'checklist'))
                        {{-- On narrow screens How it fits stays behind this link (helpGuide.js). --}}
                        <a href="javascript:void(0);" data-lt-guide-fits aria-controls="lt-help-guide-fits" aria-expanded="false" @if ($fitsShown) hidden @endif>{{ __('help.guide.how_it_fits_link') }}</a>
                    @endif
                    @if ($page === null || $page['mode'] === 'extras')
                        <a href="{{ \Leantime\Domain\Help\Services\HelpGuide::DOCS_URL }}" target="_blank" rel="noopener" @if ($page !== null && $page['mode'] === 'extras') data-lt-guide-tick="docs" @endif>{{ __('help.guide.read_docs') }} <i class="fa fa-arrow-up-right-from-square lt-help-guide__ext" aria-hidden="true"></i></a>
                    @endif
                    @foreach ($pluginRows as $row)
                        <a href="{{ $row['href'] !== '' ? $row['href'] : 'javascript:void(0);' }}" @if ($guide['rowsWait']) hidden data-lt-guide-later @endif
                           @if ($row['target'] !== '') target="{{ $row['target'] }}" @if ($row['target'] === '_blank') rel="noopener" @endif @endif
                           @if ($row['event'] !== '') data-lt-guide-event="{{ $row['event'] }}" data-lt-guide-key="{{ $row['key'] }}" @endif>{{ $row['label'] }}</a>
                    @endforeach
                    @if ($showGettingStarted)
                        {{-- My Work, new accounts: Getting started (the ring, the count, "More to try") goes for good. --}}
                        <a href="javascript:void(0);" data-lt-guide-hide-steps>{{ __('help.guide.hide_for_good') }}</a>
                    @endif
                </div>
            </div>

            @foreach ($pluginTabs as $tab)
                <div class="lt-help-guide__view lt-help-guide__tab-panel" id="lt-help-guide-panel-tab-{{ $tab['key'] }}" role="tabpanel" aria-labelledby="lt-help-guide-tab-tab-{{ $tab['key'] }}" data-lt-guide-panel="tab-{{ $tab['key'] }}">
                    {!! $tab['html'] !!}
                </div>
            @endforeach
        </section>

        {{-- What the guide says to screen readers: it opened by itself, a step got done, where Show me points. --}}
        <div class="sr-only" id="lt-help-guide-live" aria-live="polite" aria-atomic="true"></div>

        <script type="application/json" id="lt-help-guide-data">{!! json_encode($guideData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    </div>
@endif
