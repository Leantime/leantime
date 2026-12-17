{{--
    The help guide in the bottom-right corner (HelpGuide service + composer, Help/Js/helpGuide.js,
    css/components/helpGuide.css). Views: hello, steps (Getting started), page (This page) and
    plugin tabs. One clear primary per view.
--}}
@if ($guide)
    @php
        $gs = $guide['gettingStarted'];
        $page = $guide['page'];
        $tour = $guide['tour'];
        $pluginTabs = $guide['sections']['tabs'];
        $pluginRows = $guide['sections']['rows'];
        $hasTabs = $gs !== null || count($pluginTabs) > 0;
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
            'hasSteps' => $gs !== null,
        ];
    @endphp

    <div id="lt-help-guide"
         class="lt-help-guide{{ $guide['open'] ? ' is-open' : '' }}"
         data-view="{{ $guide['view'] }}">

        <button type="button" class="lt-help-guide__launch" data-lt-guide-open
                aria-expanded="{{ $guide['open'] ? 'true' : 'false' }}" aria-controls="lt-help-guide-card">
            @if ($gs !== null && $gs['stage'] === 'steps')
                @include('help::partials.helpGuideRing', ['done' => $ringDone, 'size' => 32])
            @else
                <span class="lt-help-guide__q" aria-hidden="true">?</span>
            @endif
            <span class="lt-help-guide__launch-text">
                <strong>{{ __('help.guide.help') }}</strong>
                @if ($gs !== null && $gs['stage'] === 'steps')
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
                        <button type="button" role="tab" data-lt-guide-view="page">{{ __('help.guide.this_page') }}</button>
                        @if ($gs !== null)
                            <button type="button" role="tab" data-lt-guide-view="steps" data-lt-guide-steps-tab>
                                {{ __('help.guide.getting_started') }} <span>· {{ $gs['stage'] === 'extras' ? sprintf(__('help.guide.count'), 3, 3) : $stepsCount }}</span>
                            </button>
                        @endif
                        @foreach ($pluginTabs as $tab)
                            <button type="button" role="tab" data-lt-guide-view="tab-{{ $tab['key'] }}">{{ $tab['label'] }}</button>
                        @endforeach
                    </div>
                @endif
                <button type="button" class="lt-help-guide__icon" data-lt-guide-close aria-label="{{ __('help.guide.close') }}">
                    <i class="fa fa-chevron-down" aria-hidden="true"></i>
                </button>
            </div>

            {{-- Hello: the first view for someone new. "Three steps to start" is the obvious first move. --}}
            @if ($gs !== null)
                <div class="lt-help-guide__view lt-help-guide__hello" data-lt-guide-panel="hello">
                    <h2 class="lt-help-guide__hi">{{ __('help.guide.hello.title') }}</h2>
                    <p class="lt-help-guide__lead">{{ __('help.guide.hello.lead') }}</p>
                    {{-- The top bar, in the order it reads. --}}
                    <ul class="lt-help-guide__note lt-help-guide__map">
                        @foreach ([['projects', 'fa-briefcase'], ['my_work', 'fa-house-laptop'], ['search', 'fa-magnifying-glass'], ['help', 'fa-circle-question']] as [$mapKey, $mapIcon])
                            <li><i class="fa fa-fw {{ $mapIcon }}" aria-hidden="true"></i><span><strong>{{ __('help.guide.hello.map.'.$mapKey) }}</strong> {{ __('help.guide.hello.map.'.$mapKey.'_what') }}</span></li>
                        @endforeach
                    </ul>

                    <button type="button" class="lt-help-guide__primary" data-lt-guide-view="steps">
                        @include('help::partials.helpGuideRing', ['done' => $ringDone, 'size' => 30, 'inverse' => true])
                        @if ($gs !== null && $gs['stage'] === 'extras')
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

                {{-- Getting started: the next step is the strongest thing on screen. --}}
                <div class="lt-help-guide__view lt-help-guide__steps" data-lt-guide-panel="steps">
                    <div class="lt-help-guide__subbar">
                        <button type="button" class="lt-help-guide__back" data-lt-guide-view="hello">
                            <i class="fa fa-chevron-left" aria-hidden="true"></i> {{ __('help.guide.start_here') }}
                        </button>
                        <div class="lt-help-guide__more">
                            <button type="button" class="lt-help-guide__icon" data-lt-guide-more aria-expanded="false" aria-label="{{ __('help.guide.more') }}">
                                <i class="fa fa-ellipsis" aria-hidden="true"></i>
                            </button>
                            <div class="lt-help-guide__menu" hidden>
                                <button type="button" data-lt-guide-hide-steps>{{ __('help.guide.hide_for_good') }}</button>
                            </div>
                        </div>
                    </div>

                    <div class="lt-help-guide__head">
                        @include('help::partials.helpGuideRing', ['done' => $ringDone, 'size' => 48])
                        <div>
                            @if ($gs['stage'] === 'steps')
                                <h2>{{ __('help.guide.hello.start') }}</h2>
                                <p>{{ __('help.guide.steps.sub') }}</p>
                            @else
                                <h2>{{ __('help.guide.steps.all_done') }}</h2>
                                <p>{{ __('help.guide.steps.all_done_sub') }}</p>
                            @endif
                        </div>
                    </div>

                    @if ($gs['stage'] === 'steps')
                        <ol class="lt-help-guide__list">
                            @foreach ($gs['steps'] as $step)
                                @php($isNext = $step['key'] === $gs['next'])
                                <li class="lt-help-guide__row{{ $step['done'] ? ' is-done' : '' }}{{ $isNext ? ' is-next' : '' }}">
                                    <a href="{{ $step['href'] }}">
                                        <span class="lt-help-guide__row-text">
                                            <span class="lt-help-guide__row-title">{{ $step['label'] }}</span>
                                            @if ($isNext)
                                                <span class="lt-help-guide__row-hint">{{ $step['hint'] }}</span>
                                            @endif
                                        </span>
                                        @if ($step['done'])
                                            <span class="lt-help-guide__check" aria-label="{{ __('help.guide.done') }}"><i class="fa fa-check" aria-hidden="true"></i></span>
                                        @else
                                            <span class="lt-help-guide__go" aria-hidden="true"><i class="fa fa-chevron-right"></i></span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <p class="lt-help-guide__label">{{ __('help.guide.extras.title') }}</p>
                        <ul class="lt-help-guide__list is-quiet">
                            @foreach ($gs['extras'] as $extra)
                                <li class="lt-help-guide__row{{ $extra['done'] ? ' is-done' : '' }}">
                                    <a href="{{ $extra['href'] }}"
                                       @if ($extra['external']) target="_blank" rel="noopener" @endif
                                       @if ($extra['clickTicked']) data-lt-guide-tick="{{ $extra['key'] }}" @endif>
                                        <span class="lt-help-guide__row-text"><span class="lt-help-guide__row-title">{{ $extra['label'] }}</span></span>
                                        @if ($extra['done'])
                                            <span class="lt-help-guide__check" aria-label="{{ __('help.guide.done') }}"><i class="fa fa-check" aria-hidden="true"></i></span>
                                        @else
                                            <span class="lt-help-guide__go" aria-hidden="true"><i class="fa fa-chevron-right"></i></span>
                                        @endif
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            {{-- This page: the first row is the main action (tinted). The tour gets the brand fill only while the page is new to the person. --}}
            <div class="lt-help-guide__view lt-help-guide__page" data-lt-guide-panel="page">
                @if ($page !== null)
                    <h2 class="lt-help-guide__title">{{ $page['title'] }}</h2>
                    <p class="lt-help-guide__lead">{{ $page['lead'] }}</p>

                    @if (! empty($page['items']))
                    <ul class="lt-help-guide__items">
                        @foreach ($page['items'] as $item)
                            @php($isMain = $loop->first)
                            <li class="lt-help-guide__item{{ $isMain ? ' is-main' : '' }}">
                                @if ($item['href'] !== '')
                                    <a href="{{ $item['href'] }}">
                                        <span class="lt-help-guide__item-title">{{ $item['title'] }}</span>
                                        <span class="lt-help-guide__item-text">{{ $item['text'] }}</span>
                                    </a>
                                @else
                                    <span class="lt-help-guide__item-title">{{ $item['title'] }}</span>
                                    <span class="lt-help-guide__item-text">{{ $item['text'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @endif

                    @if ($page['fits'] !== '')
                        <p class="lt-help-guide__fits"><strong>{{ __('help.guide.how_it_fits') }}</strong> {{ $page['fits'] }}</p>
                    @endif

                    @if (! empty($page['also']))
                        {{-- How it fits introduces the tiles when there is one; otherwise they get their own label. --}}
                        @if ($page['fits'] === '')
                            <h3 class="lt-help-guide__label">{{ __('help.guide.also.title') }}</h3>
                        @endif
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

                <div class="lt-help-guide__actions">
                    @if ($tour !== null)
                        <button type="button" class="{{ $guide['pageIsNew'] ? 'lt-help-guide__primary' : 'lt-help-guide__secondary' }}" data-lt-guide-tour>
                            <span class="lt-help-guide__primary-text">{{ __('links.show_me_around') }}</span>
                            <span class="lt-help-guide__primary-meta">{{ sprintf(__('help.guide.stops'), $tourStops) }}</span>
                        </button>
                    @endif
                    <div class="lt-help-guide__links">
                        @if ($guide['pageHelpModal'])
                            <a href="#/help/showOnboardingDialog?route={{ $guide['route'] }}" data-lt-guide-close-on-click>{{ __('help.guide.more_about_page') }}</a>
                        @endif
                        @if ($page === null || $tour === null)
                            <a href="{{ \Leantime\Domain\Help\Services\HelpGuide::DOCS_URL }}" target="_blank" rel="noopener">{{ __('help.guide.read_docs') }} <i class="fa fa-arrow-up-right-from-square lt-help-guide__ext" aria-hidden="true"></i></a>
                        @endif
                    </div>
                </div>
            </div>

            @foreach ($pluginTabs as $tab)
                <div class="lt-help-guide__view" data-lt-guide-panel="tab-{{ $tab['key'] }}">
                    @includeIf($tab['view'])
                </div>
            @endforeach
        </section>

        <script type="application/json" id="lt-help-guide-data">{!! json_encode($guideData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    </div>
@endif
