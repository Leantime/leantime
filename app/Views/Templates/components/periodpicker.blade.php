{{--
    Period picker — THE shared control for choosing a period (a week, a quarter, a range).

    Three variants (`variant`):
      dropdown (default)  The reports' picker, below: one pill with the preset and its range,
                          opening a menu of quarter presets plus a custom range. Needs `period`.
      stepper             ‹ Dec 7 – 13 ›: steps one period back or forward (a week in the Weekly
                          Planner and Timesheets, a month, a quarter). Needs `from` and `to`; the
                          arrows link to `prevUrl` / `nextUrl`, and a null URL disables that arrow
                          (a limit: e.g. the planner stops at this week and next). With
                          `calendarUrl` the dates open the calendar too.
      calendar            A pill with the range that opens a calendar; picking a day goes to
                          `calendarUrl` with `{date}` replaced by that day (Y-m-d). `min` / `max`
                          (Y-m-d) grey out the days outside the window.

    Stepper / calendar props:
      from, to     CarbonInterface|string  The shown period, in the user's calendar (dates).
      prevUrl      string|null  Link for ‹ ; null at the earliest allowed period.
      nextUrl      string|null  Link for › ; null at the latest allowed period.
      calendarUrl  string|null  URL with a `{date}` placeholder, for the calendar.
      min, max     string|null  Earliest / latest day the calendar offers (Y-m-d).
      unit         string  'week' (default), 'month' or 'quarter': names the arrows for assistive
                           tech ("Previous week").

    The dropdown variant:

    A single pill showing the active preset and its resolved range, opening a
    menu of quarter presets plus a custom range. Replaces the two designs that
    had drifted apart: the strategy/program decks' `.rd-picker` (this design,
    but scoped to `.rd-scope`) and the project reports' row of four separate
    `btn-secondary` pills with a loose text label beside them.

    Props:
      period  ReportPeriod  REQUIRED. The active period. One that isSoFar reads "This quarter so
                            far", with a link to the last quarter in front of it.
      url     string        REQUIRED. Page URL — preset links, the custom-range
                            form action, and the pushed browser URL. It may carry
                            its own query (`?id=5&view=changes`): the picker keeps it
                            and replaces only preset, from and to. hxUrl works the same.
      hxUrl   string|null   Optional HTMX endpoint rendering the report body.
                            When given, presets swap the body in place and fall
                            back to a full page load without JS. When null the
                            presets are plain links (the deck's behavior).
      target  string        CSS selector of the body element to swap (hxUrl only).
      hints   array         Optional per-preset caption keyed by preset value,
                            e.g. [ReportPeriod::PRESET_LAST_QUARTER => 'how did we do?'].
--}}
@props([
    'variant' => 'dropdown',
    'period' => null,
    'url' => null,
    'from' => null,
    'to' => null,
    'prevUrl' => null,
    'nextUrl' => null,
    'calendarUrl' => null,
    'min' => null,
    'max' => null,
    'unit' => 'week',
    'hxUrl' => null,
    'target' => '#reportBody',
    'hints' => [],
])

@php
    use Leantime\Domain\Reports\Models\ReportPeriod;

    $variant = in_array($variant, ['dropdown', 'stepper', 'calendar'], true) ? $variant : 'dropdown';
@endphp

@if ($variant !== 'dropdown')
    @php
        // from and to are required here: an empty value would parse as "now" and show the wrong
        // period without a word. The calendar variant is nothing without somewhere to go.
        if (blank($from) || blank($to)) {
            throw new \InvalidArgumentException('periodpicker: the '.$variant.' variant needs `from` and `to`.');
        }
        if ($variant === 'calendar' && blank($calendarUrl)) {
            throw new \InvalidArgumentException('periodpicker: the calendar variant needs `calendarUrl`.');
        }
        // Month names in the user's language: a date parsed here has no locale of its own.
        // Carbon names locales with an underscore (de_DE); the app may use a dash (de-DE).
        $userLocale = str_replace('-', '_', (string) rescue(fn () => dtHelper()->userNow()->locale(), app()->getLocale(), false));
        $toDate = fn ($value) => ($value instanceof \Carbon\CarbonInterface ? \Carbon\CarbonImmutable::instance($value) : \Carbon\CarbonImmutable::parse((string) $value))->locale($userLocale);
        $fromDate = $toDate($from);
        $toDateValue = $toDate($to);
        // "Dec 7 – 13", "Nov 30 – Dec 6", "Dec 28, 2026 – Jan 3, 2027".
        if ($fromDate->year !== $toDateValue->year) {
            $rangeLabel = $fromDate->translatedFormat('M j, Y').' – '.$toDateValue->translatedFormat('M j, Y');
        } elseif ($fromDate->month !== $toDateValue->month) {
            $rangeLabel = $fromDate->translatedFormat('M j').' – '.$toDateValue->translatedFormat('M j');
        } else {
            $rangeLabel = $fromDate->translatedFormat('M j').' – '.$toDateValue->translatedFormat('j');
        }
        $unit = in_array($unit, ['week', 'month', 'quarter'], true) ? $unit : 'week';
        $hasCalendar = ! blank($calendarUrl);
        // A passed id wins (two identical pickers on one page); otherwise one from everything that
        // makes this picker what it is.
        $pickerId = $attributes->get('id') ?: 'ltPeriodPicker'.substr(md5(implode('|', [$variant, $unit, $fromDate->toDateString(), $toDateValue->toDateString(), $calendarUrl ?? '', $prevUrl ?? '', $nextUrl ?? ''])), 0, 8);
    @endphp
    <div {{ $attributes->except('id')->class(['lt-periodpicker', 'lt-periodpicker--'.$variant]) }} id="{{ $pickerId }}" data-lt-periodpicker>
        @if ($variant === 'stepper')
            @if ($prevUrl)
                <a href="{{ $prevUrl }}" class="lt-periodpicker-step" aria-label="{{ __('label.period_prev_'.$unit) }}" data-tippy-content="{{ __('label.period_prev_'.$unit) }}"><i class="fa fa-chevron-left" aria-hidden="true"></i></a>
            @else
                <span class="lt-periodpicker-step is-disabled" aria-disabled="true" role="link" tabindex="-1" aria-label="{{ __('label.period_prev_'.$unit) }}"><i class="fa fa-chevron-left" aria-hidden="true"></i></span>
            @endif
            @if ($hasCalendar)
                <button type="button" class="lt-periodpicker-btn lt-periodpicker-btn--bare" aria-haspopup="true" aria-expanded="false">{{ $rangeLabel }}</button>
            @else
                <span class="lt-periodpicker-label">{{ $rangeLabel }}</span>
            @endif
            @if ($nextUrl)
                <a href="{{ $nextUrl }}" class="lt-periodpicker-step" aria-label="{{ __('label.period_next_'.$unit) }}" data-tippy-content="{{ __('label.period_next_'.$unit) }}"><i class="fa fa-chevron-right" aria-hidden="true"></i></a>
            @else
                <span class="lt-periodpicker-step is-disabled" aria-disabled="true" role="link" tabindex="-1" aria-label="{{ __('label.period_next_'.$unit) }}"><i class="fa fa-chevron-right" aria-hidden="true"></i></span>
            @endif
        @else
            <button type="button" class="lt-periodpicker-btn" aria-haspopup="true" aria-expanded="false">
                <i class="fa fa-calendar" aria-hidden="true"></i>
                <span class="lt-periodpicker-range">{{ $rangeLabel }}</span>
                <i class="fa fa-caret-down" aria-hidden="true"></i>
            </button>
        @endif
        @if ($variant === 'calendar' || $hasCalendar)
            {{-- The calendar (jQuery UI datepicker, drawn when the menu opens): picking a day goes to calendarUrl. --}}
            <div class="lt-periodpicker-menu lt-periodpicker-cal" hidden
                 data-url="{{ $calendarUrl }}" data-selected="{{ $fromDate->toDateString() }}"
                 @if ($min) data-min="{{ $min }}" @endif @if ($max) data-max="{{ $max }}" @endif></div>
        @endif
    </div>
@else
@php

    $presets = [
        ReportPeriod::PRESET_LAST_QUARTER => __('label.period_last_quarter'),
        ReportPeriod::PRESET_THIS_QUARTER => __('label.period_this_quarter'),
        ReportPeriod::PRESET_NEXT_QUARTER => __('label.period_next_quarter'),
    ];

    $isCustom = $period->preset === ReportPeriod::PRESET_CUSTOM;

    // The pill shows the preset NAME, never a calendar quarter label: Leantime
    // has no fiscal-quarter setting, so "Q3 2026" would be a lie for anyone
    // whose fiscal year isn't calendar-aligned. The literal range sits next to it.
    $activeName = $period->isSoFar
        ? __('label.period_this_quarter_so_far')
        : ($presets[$period->preset] ?? __('label.period_custom'));

    // Unique id per instance so two pickers on one page can't toggle each other.
    $pickerId = 'ltPeriodPicker'.substr(md5($url.$period->preset), 0, 8);

    // A URL's own query is kept, without the period's fields, so those are never sent twice. As
    // name => value pairs, because a GET form drops its action's query and needs hidden fields.
    $splitUrl = function (?string $target): array {
        [$path, $queryString] = explode('?', (string) $target, 2) + [1 => ''];
        parse_str($queryString, $query);
        unset($query['preset'], $query['from'], $query['to']);

        $pairs = [];
        foreach (array_filter(explode('&', http_build_query($query))) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $pairs[urldecode($name)] = urldecode($value);
        }

        return [$path, $pairs];
    };
    [$pagePath, $pageQuery] = $splitUrl($url);
    [$hxPath, $hxQuery] = $splitUrl($hxUrl);
    $presetUrl = fn (string $path, array $query, string $preset): string => $path.'?'.http_build_query($query + ['preset' => $preset]);
@endphp

<div {{ $attributes->merge(['class' => 'lt-periodpicker']) }} id="{{ $pickerId }}" data-lt-periodpicker>
    {{-- The report didn't open on the last quarter, its usual period: say where that is. --}}
    @if ($period->isSoFar)
        <x-global::forms.button tag="a" contentRole="link" class="lt-periodpicker-other" :link="$presetUrl($pagePath, $pageQuery, ReportPeriod::PRESET_LAST_QUARTER)">{{ $presets[ReportPeriod::PRESET_LAST_QUARTER] }}</x-global::forms.button>
    @endif
    <button type="button" class="lt-periodpicker-btn" aria-haspopup="true" aria-expanded="false">
        <i class="fa fa-calendar" aria-hidden="true"></i>
        <span class="lt-periodpicker-preset">{{ $activeName }}</span>
        <span class="lt-periodpicker-range">· {{ $period->from->setToUserTimezone()->format('M j') }} – {{ $period->to->setToUserTimezone()->format('M j, Y') }}</span>
        <i class="fa fa-caret-down" aria-hidden="true"></i>
    </button>

    <div class="lt-periodpicker-menu" hidden>
        @foreach ($presets as $presetKey => $presetLabel)
            <a href="{{ $presetUrl($pagePath, $pageQuery, $presetKey) }}"
               @if ($hxUrl)
                   hx-get="{{ $presetUrl($hxPath, $hxQuery, $presetKey) }}"
                   hx-target="{{ $target }}"
                   hx-swap="outerHTML"
                   hx-push-url="{{ $presetUrl($pagePath, $pageQuery, $presetKey) }}"
               @endif
               @if ($period->preset === $presetKey) aria-current="true" @endif
               class="lt-periodpicker-opt @if ($period->preset === $presetKey) on @endif">
                <span class="l">{{ $presetLabel }}</span>
                @if (! empty($hints[$presetKey]))
                    <span class="d">{{ $hints[$presetKey] }}</span>
                @endif
            </a>
        @endforeach

        <div class="lt-periodpicker-sep"></div>

        {{-- Custom range always submits a plain GET: the two dates need to travel
             together, so there is nothing to swap until Apply is pressed. --}}
        <form method="GET" action="{{ $pagePath }}" class="lt-periodpicker-custom">
            @foreach ($pageQuery as $queryName => $queryValue)
                <input type="hidden" name="{{ $queryName }}" value="{{ $queryValue }}" />
            @endforeach
            <input type="hidden" name="preset" value="{{ ReportPeriod::PRESET_CUSTOM }}" />
            <div class="lt-periodpicker-cl" id="{{ $pickerId }}Custom">{{ __('label.period_custom') }}</div>
            <div class="lt-periodpicker-crow" role="group" aria-labelledby="{{ $pickerId }}Custom">
                <label class="sr-only" for="{{ $pickerId }}From">{{ __('label.period_from') }}</label>
                <input type="text" name="from" id="{{ $pickerId }}From" class="lt-periodpicker-input periodPickerDate"
                       placeholder="{{ __('label.period_from') }}"
                       value="{{ $isCustom ? $period->from->setToUserTimezone()->formatDateForUser() : '' }}" />
                <span class="lt-periodpicker-dash" aria-hidden="true">–</span>
                <label class="sr-only" for="{{ $pickerId }}To">{{ __('label.period_to') }}</label>
                <input type="text" name="to" id="{{ $pickerId }}To" class="lt-periodpicker-input periodPickerDate"
                       placeholder="{{ __('label.period_to') }}"
                       value="{{ $isCustom ? $period->to->setToUserTimezone()->formatDateForUser() : '' }}" />
                <button type="submit" class="lt-periodpicker-apply">{{ __('label.period_apply') }}</button>
            </div>
        </form>
    </div>
</div>
@endif

@once('lt-periodpicker-script')
    @push('scripts')
        <script>
            (function () {
                'use strict';

                // This can run again on the same page: when htmx restores it after Back or Forward, and
                // after a dialog refreshed it. The new listeners replace the ones from before, because
                // two sets would open and close the menu in one click.
                if (window.ltPeriodPickerListeners) { window.ltPeriodPickerListeners.abort(); }
                window.ltPeriodPickerListeners = new AbortController();
                var listening = { signal: window.ltPeriodPickerListeners.signal };

                function closeAll(except) {
                    document.querySelectorAll('[data-lt-periodpicker]').forEach(function (p) {
                        if (p === except) { return; }
                        var menu = p.querySelector('.lt-periodpicker-menu');
                        var trigger = p.querySelector('.lt-periodpicker-btn');
                        if (menu) { menu.setAttribute('hidden', ''); }
                        if (trigger) { trigger.setAttribute('aria-expanded', 'false'); }
                    });
                }

                function setOpen(picker, open) {
                    var menu = picker.querySelector('.lt-periodpicker-menu');
                    var trigger = picker.querySelector('.lt-periodpicker-btn');
                    if (menu) { menu.toggleAttribute('hidden', !open); }
                    if (trigger) { trigger.setAttribute('aria-expanded', open ? 'true' : 'false'); }
                }

                // Delegated, so pickers swapped in by HTMX work without re-init.
                document.addEventListener('click', function (e) {
                    var root = e.target.closest('[data-lt-periodpicker]');
                    var btn = e.target.closest('[data-lt-periodpicker] .lt-periodpicker-btn');

                    if (btn && root) {
                        var willOpen = root.querySelector('.lt-periodpicker-menu').hasAttribute('hidden');
                        closeAll(root);
                        setOpen(root, willOpen);
                        if (willOpen) { initCalendar(root); }
                        return;
                    }

                    // Picking a preset closes the menu — with hx-get the body swaps in
                    // place, so nothing else would dismiss it and it hung open over the
                    // report until the next outside click.
                    if (e.target.closest('.lt-periodpicker-opt')) {
                        closeAll();
                        if (root) { setOpen(root, false); }
                        return;
                    }

                    // Anywhere else inside an open menu (typing a range, picking a date
                    // in the calendar overlay): leave it alone.
                    if (e.target.closest('.lt-periodpicker-menu')) { return; }

                    closeAll();
                }, listening);

                // The report swaps in place and this menu stays, so the "current" mark moves to the
                // chosen period, once its report has loaded.
                document.addEventListener('htmx:afterOnLoad', function (e) {
                    var picked = e.detail && e.detail.successful !== false && e.detail.elt;
                    if (!picked || !picked.matches || !picked.matches('.lt-periodpicker-opt[hx-get]')) { return; }
                    picked.closest('[data-lt-periodpicker]').querySelectorAll('.lt-periodpicker-opt').forEach(function (option) {
                        option.classList.toggle('on', option === picked);
                        option.removeAttribute('aria-current');
                    });
                    picked.setAttribute('aria-current', 'true');
                }, listening);

                document.addEventListener('keydown', function (e) {
                    if (e.key !== 'Escape') { return; }
                    // Focus inside an open menu (the calendar, the custom range) goes back to the
                    // button that opened it, so keyboard users aren't left on the page's body.
                    var openRoot = e.target.closest && e.target.closest('[data-lt-periodpicker]');
                    var opener = openRoot && openRoot.querySelector('.lt-periodpicker-btn');
                    if (opener && e.target !== opener && openRoot.querySelector('.lt-periodpicker-menu:not([hidden])')) {
                        opener.focus();
                    }
                    // Reset aria-expanded too, or screen readers keep announcing the
                    // trigger as expanded after the menu is gone.
                    closeAll();
                }, listening);

                // Before htmx swaps the page for another one from the history: an open calendar would
                // stay on top of that page.
                document.addEventListener('htmx:beforeHistorySave', function () {
                    closeAll();
                    if (!window.jQuery || !jQuery.datepicker) { return; }
                    jQuery('.lt-periodpicker-input').filter(function () { return !!jQuery.data(this, 'datepicker'); }).datepicker('hide');
                    jQuery.datepicker.dpDiv.stop(true, true);
                }, listening);

                // The calendar variant (and a stepper with a calendarUrl): an inline datepicker in the
                // menu; picking a day goes to the URL with {date} replaced by that day (Y-m-d).
                function isoDay(date) {
                    var m = date.getMonth() + 1, d = date.getDate();
                    return date.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (d < 10 ? '0' : '') + d;
                }

                // "2026-12-07" to a local date; anything else (a min or max in another format) is no limit.
                function parseDay(value) {
                    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || '');
                    if (!m) { return null; }
                    var day = new Date(+m[1], +m[2] - 1, +m[3]);
                    return isNaN(day.getTime()) ? null : day;
                }

                // jQuery UI's inline calendar draws its month arrows as links without an href, so
                // they can't be reached with Tab. After every redraw they become buttons for the
                // keyboard; `refocus` puts focus back on the arrow that was used.
                function decorateMonthArrows(cal, refocus) {
                    cal.querySelectorAll('.ui-datepicker-prev, .ui-datepicker-next').forEach(function (arrow) {
                        var disabled = arrow.classList.contains('ui-state-disabled');
                        arrow.setAttribute('role', 'button');
                        arrow.setAttribute('tabindex', disabled ? '-1' : '0');
                        arrow.setAttribute('aria-label', arrow.getAttribute('title') || '');
                        if (disabled) { arrow.setAttribute('aria-disabled', 'true'); }
                    });
                    if (refocus) {
                        var again = cal.querySelector(refocus);
                        if (again) { again.focus(); }
                    }
                }

                // The page htmx restores is a copy: its fields look set up but nothing listens, and its
                // #ui-datepicker-div is not the one jQuery UI draws in. Removed, so both are made anew.
                function forgetCopies(elements) {
                    jQuery('[id="ui-datepicker-div"]').not(jQuery.datepicker.dpDiv).remove();
                    elements.filter('.hasDatepicker').each(function () {
                        if (jQuery.data(this, 'datepicker')) { return; }
                        this.classList.remove('hasDatepicker');
                        if (this.matches('.lt-periodpicker-cal')) { this.innerHTML = ''; }
                    });
                }

                function initCalendar(root) {
                    var cal = root.querySelector('.lt-periodpicker-cal');
                    if (!cal || !window.jQuery || !jQuery.fn.datepicker) { return; }
                    forgetCopies(jQuery(cal));
                    if (cal.classList.contains('hasDatepicker')) { return; }
                    var base = window.leantime && leantime.dateController && leantime.dateController.getBaseDatePickerConfig
                        ? leantime.dateController.getBaseDatePickerConfig()
                        : {};
                    delete base.beforeShow;
                    delete base.onSelect;
                    jQuery(cal).datepicker(jQuery.extend(base, {
                        defaultDate: parseDay(cal.dataset.selected),
                        minDate: parseDay(cal.dataset.min),
                        maxDate: parseDay(cal.dataset.max),
                        // Periods here are ISO weeks, so the calendar starts on Monday whatever the language.
                        firstDay: 1,
                        onChangeMonthYear: function () {
                            setTimeout(function () { decorateMonthArrows(cal, cal.dataset.refocus || null); cal.dataset.refocus = ''; }, 0);
                        },
                        onSelect: function () {
                            var picked = jQuery(cal).datepicker('getDate');
                            if (picked && cal.dataset.url) {
                                window.location.href = cal.dataset.url.replace('{date}', isoDay(picked));
                            }
                        }
                    }));
                    decorateMonthArrows(cal, null);

                    // A month arrow redraws the calendar before its click reaches the document,
                    // so the clicked link is gone by then and the outside-click check would close
                    // the menu. Clicks inside the calendar stay inside it.
                    cal.addEventListener('click', function (e) { e.stopPropagation(); });
                    cal.addEventListener('keydown', function (e) {
                        var arrow = e.target.closest && e.target.closest('.ui-datepicker-prev, .ui-datepicker-next');
                        if (!arrow || (e.key !== 'Enter' && e.key !== ' ')) { return; }
                        e.preventDefault();
                        if (arrow.classList.contains('ui-state-disabled')) { return; }
                        cal.dataset.refocus = arrow.classList.contains('ui-datepicker-prev') ? '.ui-datepicker-prev' : '.ui-datepicker-next';
                        jQuery(arrow).trigger('click');
                    });
                }

                function initDatepickers() {
                    if (!window.jQuery || !jQuery.fn.datepicker) { return; }
                    var fields = jQuery('.lt-periodpicker-input');
                    if (!fields.length) { return; }
                    forgetCopies(fields);
                    fields.not('.hasDatepicker').datepicker({
                        dateFormat: window.leantime.dateHelper.getFormatFromSettings('dateformat', 'jquery'),
                    });
                }

                if (document.readyState !== 'loading') { initDatepickers(); }
                else { document.addEventListener('DOMContentLoaded', initDatepickers, listening); }
                document.addEventListener('htmx:load', initDatepickers, listening);
            })();
        </script>
    @endpush
@endonce
