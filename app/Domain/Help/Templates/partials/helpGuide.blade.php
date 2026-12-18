{{--
    The help guide in the bottom-right corner (HelpGuide service + composer, Help/Js/helpGuide.js,
    css/components/helpGuide.css). Views: page (the next step, with "Show me"), hello (My Work,
    new accounts) and plugin tabs. One thing asks for attention at a time.
--}}
@if ($guide)
    @php
        $gs = $guide['gettingStarted'];
        $page = $guide['page'];
        $tour = $guide['tour'];
        $pluginTabs = $guide['sections']['tabs'];
        $pluginRows = $guide['sections']['rows'];
        $onMyWork = $guide['onMyWork'];
        // Getting started shows on My Work only: the ring on the button, the hello, "More to try".
        $showHello = $gs !== null && $onMyWork;
        $showRing = $showHello && $gs['stage'] === 'steps';
        $hasTabs = count($pluginTabs) > 0;
        $ringDone = $gs === null ? 0 : ($gs['stage'] === 'extras' ? 3 : $gs['done']);
        $stepsCount = $gs === null ? '' : sprintf(__('help.guide.count'), $gs['done'], $gs['total']);
        $tourStops = $tour === null ? 0 : count($tour['stops']);
        // The My Work tour from anywhere: on My Work it starts here, elsewhere it opens My Work first.
        $myWorkTourHere = $tour !== null && $tour['key'] === 'my-work';
        $guideData = [
            'page' => $page['key'] ?? null,
            'autoOpen' => $guide['autoOpen'],
            'dot' => $guide['dot'],
            'tour' => $tour,
            'autoTick' => $page['autoTick'] ?? [],
            'coach' => $guide['coach'] ? [
                'text' => __('help.guide.coach.text'),
                'close' => __('help.guide.close'),
                'selector' => '#yourToDoContainer [data-lt-add-toggle]',
                'first' => true,
            ] : null,
            'openAfterTodo' => $guide['openAfterTodo'],
            'closeLabel' => __('help.guide.close'),
            'countFormat' => __('help.guide.count_done'),
            'launchFormat' => __('help.guide.getting_started').' · '.__('help.guide.count'),
        ];
    @endphp

    <div id="lt-help-guide"
         class="lt-help-guide{{ $guide['open'] ? ' is-open' : '' }}"
         data-view="{{ $guide['view'] }}">

        <button type="button" class="lt-help-guide__launch" data-lt-guide-open
                aria-expanded="{{ $guide['open'] ? 'true' : 'false' }}" aria-controls="lt-help-guide-card">
            @include('help::partials.helpGuideLeo', ['steps' => $showRing, 'done' => $ringDone])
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
                        <button type="button" role="tab" data-lt-guide-view="page">{{ __('help.guide.tab_guide') }}</button>
                        @foreach ($pluginTabs as $tab)
                            <button type="button" role="tab" data-lt-guide-view="tab-{{ $tab['key'] }}" @if ($tab['wide']) data-lt-guide-wide @endif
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
                @if ($showHello)
                    {{-- My Work, new accounts: "Start here" (the hello) and "Hide for good". --}}
                    <div class="lt-help-guide__more">
                        <button type="button" class="lt-help-guide__icon" data-lt-guide-more aria-expanded="false" aria-label="{{ __('help.guide.more') }}">
                            <i class="fa fa-ellipsis" aria-hidden="true"></i>
                        </button>
                        <div class="lt-help-guide__menu" hidden>
                            <button type="button" data-lt-guide-view="hello">{{ __('help.guide.start_here') }}</button>
                            <button type="button" data-lt-guide-hide-steps>{{ __('help.guide.hide_for_good') }}</button>
                        </div>
                    </div>
                @endif
                <button type="button" class="lt-help-guide__icon" data-lt-guide-close aria-label="{{ __('help.guide.close') }}">
                    <i class="fa fa-chevron-down" aria-hidden="true"></i>
                </button>
            </div>

            {{-- Hello (My Work, new accounts): the top bar in four lines; the button opens the checklist. --}}
            @if ($showHello)
                <div class="lt-help-guide__view lt-help-guide__hello" data-lt-guide-panel="hello">
                    <h2 class="lt-help-guide__hi">{{ __('help.guide.hello.title') }}</h2>
                    <p class="lt-help-guide__lead">{{ __('help.guide.hello.lead') }}</p>
                    {{-- The top bar, in the order it reads. --}}
                    <ul class="lt-help-guide__note lt-help-guide__map">
                        @foreach ([['projects', 'fa-briefcase'], ['my_work', 'fa-house-laptop'], ['search', 'fa-magnifying-glass'], ['help', 'fa-circle-question']] as [$mapKey, $mapIcon])
                            <li><i class="fa fa-fw {{ $mapIcon }}" aria-hidden="true"></i><span><strong>{{ __('help.guide.hello.map.'.$mapKey) }}</strong> {{ __('help.guide.hello.map.'.$mapKey.'_what') }}</span></li>
                        @endforeach
                    </ul>

                    <button type="button" class="lt-help-guide__primary" data-lt-guide-view="page">
                        @include('help::partials.helpGuideRing', ['done' => $ringDone, 'size' => 30, 'inverse' => true])
                        @if ($gs['stage'] === 'extras')
                            <span class="lt-help-guide__primary-text">{{ __('help.guide.extras.title') }}</span>
                            <span class="lt-help-guide__primary-meta">{{ __('help.guide.steps.all_done') }}</span>
                        @else
                            <span class="lt-help-guide__primary-text">{{ __('help.guide.hello.start') }}</span>
                            <span class="lt-help-guide__primary-meta">{{ sprintf(__('help.guide.count_done'), $ringDone, 3) }}</span>
                        @endif
                    </button>

                    <div class="lt-help-guide__links">
                        @if ($myWorkTourHere)
                            <a href="javascript:void(0);" data-lt-guide-tour>{{ __('links.show_me_around') }}</a>
                        @else
                            <a href="{{ BASE_URL }}/dashboard/home?helpTour=my-work">{{ __('links.show_me_around') }}</a>
                        @endif
                        <a href="{{ \Leantime\Domain\Help\Services\HelpGuide::DOCS_URL }}" target="_blank" rel="noopener">{{ __('help.guide.read_docs') }} <i class="fa fa-arrow-up-right-from-square lt-help-guide__ext" aria-hidden="true"></i></a>
                        @foreach ($pluginRows as $row)
                            <a href="{{ $row['href'] !== '' ? $row['href'] : 'javascript:void(0);' }}"
                               @if ($row['target'] !== '') target="{{ $row['target'] }}" @if ($row['target'] === '_blank') rel="noopener" @endif @endif
                               @if ($row['event'] !== '') data-lt-guide-event="{{ $row['event'] }}" data-lt-guide-key="{{ $row['key'] }}" @endif>{{ $row['label'] }}</a>
                        @endforeach
                    </div>
                </div>
            @endif

            {{--
                This page. With steps left: one next step, open, with a sentence and "Show me"; the
                others are one quiet line each. All done: a calm line. How it fits shows in full the
                first time the guide opens on a page, then behind a link.
            --}}
            <div class="lt-help-guide__view lt-help-guide__page" data-lt-guide-panel="page">
                @php
                    // Pages without steps (the project overview, plugin pages) and finished pages show it in full.
                    $fitsShown = $page !== null && $page['fits'] !== '' && ($guide['fitsOpen'] || $page['mode'] !== 'checklist');
                @endphp
                @if ($page !== null)
                    @if ($page['mode'] === 'extras')
                        <h2 class="lt-help-guide__title">{{ __('help.guide.all_done_more') }}</h2>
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
                        <h2 class="lt-help-guide__title">
                            {{ $page['title'] }}
                            <span class="lt-help-guide__count" data-lt-guide-count data-total="{{ $page['total'] }}">· {{ sprintf(__('help.guide.count_done'), $page['done'], $page['total']) }}</span>
                        </h2>
                        <div class="lt-help-guide__progress" aria-hidden="true">
                            @foreach ($page['items'] as $item)
                                @if ($item['done'] !== null)
                                    <i class="{{ $item['done'] ? 'is-on' : '' }}"></i>
                                @endif
                            @endforeach
                        </div>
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
                                        <span class="lt-help-guide__next-label">{{ __('help.guide.next') }}</span>
                                        <span class="lt-help-guide__step-title">{{ $item['title'] }}@if ($isDone)<span class="sr-only"> ({{ __('help.guide.done') }})</span>@endif</span>
                                        @if ($item['text'] !== '')
                                            <p class="lt-help-guide__step-text">{{ $item['text'] }}</p>
                                        @endif
                                        @if ($item['target'] !== '' || $tour !== null)
                                            <button type="button" class="lt-help-guide__show"
                                                    data-lt-guide-show="{{ $item['target'] }}"
                                                    @if ($item['source'] !== '') data-lt-guide-source="{{ $item['source'] }}" @endif
                                                    @if (trim($item['targetPoints'], '|') !== '') data-lt-guide-points="{{ $item['targetPoints'] }}" @endif
                                                    @if ($item['emptyTarget'] !== '') data-lt-guide-empty="{{ $item['emptyTarget'] }}" data-lt-guide-empty-point="{{ $item['emptyPoint'] }}" @endif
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

                    @if (! empty($page['also']))
                        <ul class="lt-help-guide__also">
                            @foreach ($page['also'] as $tile)
                                <li><a href="{{ $tile['href'] }}">
                                    <i class="fa fa-fw {{ $tile['icon'] }}" aria-hidden="true"></i>
                                    <span><strong>{{ $tile['title'] }}</strong>{{ $tile['text'] }}</span>
                                </a></li>
                            @endforeach
                        </ul>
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
                    @if ($tour !== null)
                        <a href="javascript:void(0);" data-lt-guide-tour>{{ sprintf(__('help.guide.tour_link'), $tourStops) }}</a>
                    @endif
                    @if ($guide['pageHelpModal'])
                        <a href="#/help/showOnboardingDialog?route={{ $guide['route'] }}" data-lt-guide-close-on-click>{{ __('help.guide.more_about_page') }}</a>
                    @endif
                    @if ($page === null || $tour === null || $page['mode'] === 'extras')
                        <a href="{{ \Leantime\Domain\Help\Services\HelpGuide::DOCS_URL }}" target="_blank" rel="noopener">{{ __('help.guide.read_docs') }} <i class="fa fa-arrow-up-right-from-square lt-help-guide__ext" aria-hidden="true"></i></a>
                    @endif
                </div>
            </div>

            @foreach ($pluginTabs as $tab)
                <div class="lt-help-guide__view lt-help-guide__tab-panel" data-lt-guide-panel="tab-{{ $tab['key'] }}">
                    @includeIf($tab['view'])
                </div>
            @endforeach
        </section>

        <script type="application/json" id="lt-help-guide-data">{!! json_encode($guideData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    </div>
@endif
