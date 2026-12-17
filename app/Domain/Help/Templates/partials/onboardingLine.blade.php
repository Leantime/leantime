{{--
    Onboarding progress line on My Work: three first steps that tick themselves, then a row of
    optional extras. Data: Help\Composers\OnboardingLine → Help\Services\OnboardingProgress.
    States are saved per user via Api.Api.setSubmenuState (UiState).
--}}
@if (! empty($onboardingLine))
    @php
        $stepLabels = [
            'todo' => __('label.onboarding_line_step_todo'),
            'plan' => __('label.onboarding_line_step_plan'),
            'timer' => __('label.onboarding_line_step_timer'),
        ];
        $stepHints = [
            'todo' => __('text.onboarding_line_hint_todo'),
            'plan' => __('text.onboarding_line_hint_plan'),
            'timer' => __('text.onboarding_line_hint_timer'),
        ];
        $stepKeys = array_keys($onboardingLine['steps']);
        $lastDone = -1;
        foreach ($stepKeys as $i => $key) {
            if ($onboardingLine['steps'][$key]) {
                $lastDone = $i;
            }
        }
        $current = array_search(false, $onboardingLine['steps'], true);

        $extraLinks = [
            'app' => ['label' => __('label.onboarding_line_extra_app'), 'href' => 'https://docs.leantime.io/using-leantime/mobile-app/', 'external' => true],
            'logicmodel' => ['label' => __('label.onboarding_line_extra_logicmodel'), 'href' => BASE_URL.'/logicmodelcanvas/showCanvas', 'external' => false],
            'community' => ['label' => __('label.onboarding_line_extra_community'), 'href' => 'https://discord.gg/4zMzJtAq9z', 'external' => true],
            'docs' => ['label' => __('label.onboarding_line_extra_docs'), 'href' => 'https://docs.leantime.io/', 'external' => true],
        ];
        $clickTicked = \Leantime\Domain\Help\Services\OnboardingProgress::CLICK_TICKED;
    @endphp

    <section class="lt-onboarding-line" data-lt-onboarding-line aria-label="{{ __('label.onboarding_line_name') }}">

        @if ($onboardingLine['stage'] === 'steps')
            <ol class="lt-onboarding-line__steps">
                @foreach ($stepKeys as $i => $key)
                    @php($done = $onboardingLine['steps'][$key])
                    <li class="lt-onboarding-line__step {{ $done ? 'is-done' : '' }} {{ $i <= $lastDone ? 'is-reached' : '' }}"
                        @if ($key === $current) aria-current="step" @endif>
                        <span class="lt-onboarding-line__dot" aria-hidden="true">
                            @if ($done)
                                <i class="fa-solid fa-check"></i>
                            @endif
                        </span>
                        <span class="lt-onboarding-line__label">
                            {{ $stepLabels[$key] }}
                            @if ($done)
                                <span class="sr-only">({{ __('label.onboarding_line_done') }})</span>
                            @endif
                        </span>
                        @if ($key === $current)
                            <span class="lt-onboarding-line__hint">{{ $stepHints[$key] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        @else
            <span class="lt-onboarding-line__extras-title">{{ __('label.onboarding_line_extras') }}</span>
            <ul class="lt-onboarding-line__extras">
                @foreach ($onboardingLine['extras'] as $key => $done)
                    <li class="lt-onboarding-line__extra {{ $done ? 'is-done' : '' }}">
                        <span class="lt-onboarding-line__dot lt-onboarding-line__dot--small" aria-hidden="true">
                            <i class="fa-solid fa-check"></i>
                        </span>
                        <a href="{{ $extraLinks[$key]['href'] }}"
                           @if ($extraLinks[$key]['external']) target="_blank" rel="noopener" @endif
                           @if (in_array($key, $clickTicked, true)) data-lt-onboarding-tick="{{ $key }}" @endif>{{ $extraLinks[$key]['label'] }}</a>
                        <span class="sr-only" data-lt-onboarding-done-text @if (! $done) hidden @endif>({{ __('label.onboarding_line_done') }})</span>
                    </li>
                @endforeach
            </ul>
        @endif

        <button type="button" class="lt-onboarding-line__hide" data-lt-onboarding-hide
                aria-label="{{ __('label.onboarding_line_hide') }}" data-tippy-content="{{ __('label.onboarding_line_hide') }}">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
    </section>

    <style>
        .lt-onboarding-line {
            /* Empty dots and the unfilled line: visible on light and dark backgrounds. */
            --lt-onboarding-line-track: color-mix(in srgb, var(--primary-font-color) 30%, transparent);
            --lt-onboarding-line-fill: var(--main-action-bg, var(--primary-color));
            --lt-onboarding-line-muted: var(--color-text-muted, var(--primary-font-color));
            position: relative;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px 16px;
            /* Same gutter as the dashboard grid items (inset 0 15px 15px 0). */
            margin: 0 15px 15px 0;
            padding: 10px 44px 10px 16px;
            background: var(--secondary-background);
            color: var(--primary-font-color);
            border-radius: var(--box-radius);
            box-shadow: var(--regular-shadow, none);
            font-size: var(--font-size-s, 12px);
        }
        .lt-onboarding-line__steps {
            display: flex;
            flex: 1 1 auto;
            max-width: 720px;
            margin: 0 auto;
            padding: 0;
            list-style: none;
        }
        .lt-onboarding-line__step {
            position: relative;
            display: flex;
            flex: 1 1 0;
            flex-direction: column;
            align-items: center;
            gap: 4px;
            min-width: 0;
            padding: 0 6px;
            text-align: center;
        }
        /* The line between two steps: from the previous dot to this one. */
        .lt-onboarding-line__step + .lt-onboarding-line__step::before {
            content: "";
            position: absolute;
            top: 9px;
            left: calc(-50% + 14px);
            right: calc(50% + 14px);
            height: 2px;
            border-radius: 1px;
            background: var(--lt-onboarding-line-track);
        }
        .lt-onboarding-line__step.is-reached::before {
            background: var(--lt-onboarding-line-fill);
        }
        .lt-onboarding-line__dot {
            display: inline-flex;
            flex: none;
            align-items: center;
            justify-content: center;
            width: 20px;
            height: 20px;
            border: 2px solid var(--lt-onboarding-line-track);
            border-radius: 50%;
            background: var(--secondary-background);
            font-size: 10px;
            line-height: 1;
        }
        .is-done > .lt-onboarding-line__dot {
            border-color: var(--lt-onboarding-line-fill);
            background: var(--lt-onboarding-line-fill);
            color: var(--main-action-color, #fff);
        }
        .lt-onboarding-line__step[aria-current="step"] > .lt-onboarding-line__dot {
            border-color: var(--lt-onboarding-line-fill);
        }
        .lt-onboarding-line__label {
            font-weight: 600;
            line-height: 1.3;
        }
        .lt-onboarding-line__step:not(.is-done):not([aria-current]) > .lt-onboarding-line__label {
            color: var(--lt-onboarding-line-muted);
            font-weight: 400;
        }
        .lt-onboarding-line__hint {
            color: var(--lt-onboarding-line-muted);
            line-height: 1.3;
        }
        .lt-onboarding-line__extras-title {
            font-weight: 600;
        }
        .lt-onboarding-line__extras {
            display: flex;
            flex-wrap: wrap;
            gap: 6px 20px;
            margin: 0;
            padding: 0;
            list-style: none;
        }
        .lt-onboarding-line__extra {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .lt-onboarding-line__extra a {
            color: var(--color-text-link, var(--primary-color));
        }
        .lt-onboarding-line__dot--small {
            width: 16px;
            height: 16px;
            border-width: 1.5px;
            font-size: 8px;
        }
        .lt-onboarding-line__extra:not(.is-done) .lt-onboarding-line__dot--small i {
            visibility: hidden;
        }
        .lt-onboarding-line__hide {
            position: absolute;
            top: 6px;
            right: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            padding: 0;
            border: 0;
            border-radius: var(--element-radius, 6px);
            background: transparent;
            color: var(--lt-onboarding-line-muted);
            cursor: pointer;
        }
        .lt-onboarding-line__hide:hover,
        .lt-onboarding-line__hide:focus-visible {
            background: var(--lt-onboarding-line-track);
            color: var(--primary-font-color);
        }
        @media (max-width: 575px) {
            .lt-onboarding-line { padding-left: 8px; }
            .lt-onboarding-line__step { padding: 0 2px; }
        }
    </style>

    <script>
        (function () {
            var line = document.querySelector('[data-lt-onboarding-line]');
            if (!line || line.dataset.ltReady) {
                return;
            }
            line.dataset.ltReady = '1';

            function save(name) {
                if (!window.leantime || typeof leantime.rpc !== 'function') {
                    return;
                }
                leantime.rpc('Api.Api.setSubmenuState', { submenu: name, state: '1' })
                    .catch(function (e) { console.error('Could not save the onboarding state', e); });
            }

            line.addEventListener('click', function (event) {
                if (event.target.closest('[data-lt-onboarding-hide]')) {
                    save(@json(\Leantime\Domain\Help\Services\OnboardingProgress::STATE_HIDDEN));
                    line.remove();
                    return;
                }

                var link = event.target.closest('[data-lt-onboarding-tick]');
                if (link) {
                    save(@json(\Leantime\Domain\Help\Services\OnboardingProgress::STATE_DONE) + link.getAttribute('data-lt-onboarding-tick'));
                    var item = link.closest('li');
                    item.classList.add('is-done');
                    var doneText = item.querySelector('[data-lt-onboarding-done-text]');
                    if (doneText) {
                        doneText.hidden = false;
                    }
                }
            });
        })();
    </script>
@endif
