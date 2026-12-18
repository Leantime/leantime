{{--
    Goal metric readout — RA planbar language: filled progress + striped
    remaining, quarter score marks, a position marker at the current value,
    start/goal anchored under the bar's ends, and an explicit "N to go".
    The number IS the input (RA inline pattern): blur-when-changed hx-posts
    to goalProgress/updateValue, which re-renders this partial into #gvReadout.

    Expects: $canvasItem (id, metricType, startValue, currentValue, endValue,
    setting, description). Shared by the dialog and the HxController. Set
    $readoutOob when rendering it as an out-of-band refresh beside another partial.
--}}
@php
    $roType = $canvasItem['metricType'] ?: 'number';
    $roStart = (float) ($canvasItem['startValue'] ?? 0);
    $roCur = (float) ($canvasItem['currentValue'] ?? 0);
    $roGoal = (float) ($canvasItem['endValue'] ?? 0);
    $roHasRange = ($roGoal - $roStart) != 0;
    $roPct = $roHasRange ? max(0, min(100, (($roCur - $roStart) / ($roGoal - $roStart)) * 100)) : 0;
    $roFmt = function ($v) use ($roType) {
        $v = (float) $v;
        if ($roType === 'percent') {
            return rtrim(rtrim(number_format($v, 2), '0'), '.').'%';
        }
        if ($roType === 'currency') {
            return '$'.number_format($v, $v == floor($v) ? 0 : 2);
        }

        return rtrim(rtrim(number_format($v, 2), '0'), '.');
    };
    $roReached = $roHasRange && $roPct >= 100;
    // Works for decreasing goals too (goal < start): distance left to travel.
    $roRemaining = abs($roGoal - $roCur);
    // Inline blur-save needs a PERSISTED goal: on the create form (id empty)
    // an hx-post with itemId=0 would swap the readout back to zeros and wipe
    // the value the user just typed — new goals get a plain input that
    // submits with the create form instead.
    $roLive = (int) ($canvasItem['id'] ?? 0) > 0;
    // linkAndReport current values are computed from children; milestone-linked percent
    // goals compute theirs from milestone completion; viewers can't write — all render the
    // number as static text instead of an input.
    // A new goal is saved under goals.create, an existing one under goals.edit.
    $roMilestoneDriven = ($canvasItem['currentValueSource'] ?? '') === 'milestones';
    $roEditable = \Illuminate\Support\Facades\Gate::allows($roLive ? 'goals.edit' : 'goals.create', $canvasItem['projectId'] ?? null) && ($canvasItem['setting'] ?? '') !== 'linkAndReport' && ! $roMilestoneDriven;
@endphp
<div class="gv-metric-bar" id="gvReadout" @if ($readoutOob ?? false) hx-swap-oob="outerHTML" @endif>
    {{-- WHAT is being measured — without it the tab is a bare number. --}}
    @if (trim((string) ($canvasItem['description'] ?? '')) !== '')
        <div class="gv-mb-metric">{{ $canvasItem['description'] }}</div>
    @endif
    {{-- How far away it ISN'T — the missing half of every progress bar. --}}
    @if ($roHasRange)
        <div class="gv-mb-top">
            <span class="gv-mb-togo">
                @if ($roReached)
                    {{ __('goalcanvas.goal_reached') }}
                @else
                    {{ sprintf(__('goalcanvas.to_go'), $roFmt($roRemaining)) }}
                @endif
            </span>
        </div>
    @endif
    {{-- Scored track (RA planbar language) + resolved % — the % column
         width/gap matches the milestone rows so both right edges align. --}}
    <div class="gv-mb-barrow">
        <div class="gv-mb-scalewrap">
            <div class="gv-track gv-track--scored" aria-hidden="true">
                <div class="gv-fill" style="width:{{ $roPct }}%"></div>
                <span class="gv-tick" style="left:25%"></span>
                <span class="gv-tick" style="left:50%"></span>
                <span class="gv-tick" style="left:75%"></span>
                @if ($roPct > 0 && $roPct < 100)
                    <span class="gv-marker" style="left:{{ $roPct }}%"></span>
                @endif
            </div>
            {{-- Start / Now / Goal, each with its label. The current value used to
                 sit alone above the bar with no visible label at all — only an
                 aria-label and a tooltip — so a bare "99" gave the reader nothing
                 to anchor it to. It now sits centred under the bar between the two
                 anchors it lives between, and all three are named. The label
                 strings (v_start / v_now / v_goal) already existed. --}}
            <div class="gv-scale">
                <span class="gv-scale-col">
                    <span class="gv-scale-lbl">{{ __('goalcanvas.v_start') }}</span>
                    <span class="gv-scale-val">{{ $roFmt($roStart) }}</span>
                </span>

                <span class="gv-scale-col gv-scale-col--now">
                    <span class="gv-scale-lbl">{{ __('goalcanvas.v_now') }}</span>
                    @if ($roEditable && $roLive)
                        <input class="gv-mb-input" type="number" step="0.01" name="currentValue"
                               value="{{ $roCur == floor($roCur) ? (int) $roCur : $roCur }}"
                               aria-label="{{ __('goalcanvas.update_current') }}"
                               data-tippy-content="{{ __('goalcanvas.update_current') }}"
                               hx-post="{{ BASE_URL }}/hx/goalcanvas/goalProgress/updateValue"
                               hx-vals='{"itemId": {{ (int) $canvasItem['id'] }}}'
                               hx-headers='{"X-CSRF-TOKEN": "{{ csrf_token() }}"}'
                               hx-trigger="blur changed"
                               hx-target="#gvReadout"
                               hx-swap="outerHTML">
                    @elseif ($roEditable)
                        {{-- New goal: same editable number, no HTMX — the value rides
                             the create form's own submit. --}}
                        <input class="gv-mb-input" type="number" step="0.01" name="currentValue"
                               value="{{ $roCur == floor($roCur) ? (int) $roCur : $roCur }}"
                               aria-label="{{ __('goalcanvas.update_current') }}"
                               data-tippy-content="{{ __('goalcanvas.update_current') }}">
                    @else
                        <span class="gv-mb-now" @if (($canvasItem['setting'] ?? '') === 'linkAndReport') data-tippy-content="{{ __('text.current_value_calculated_from_children') }}" @elseif ($roMilestoneDriven) data-tippy-content="{{ __('text.current_value_calculated_from_milestones') }}" @endif>{{ $roFmt($roCur) }}</span>
                        {{-- Static readout (computed / viewer) submits no editable
                             currentValue, and EditCanvasItem defaults an absent one to
                             '' — which would blank the metric when the user saves other
                             fields. Round the displayed value back through the form. --}}
                        <input type="hidden" name="currentValue" value="{{ $roCur == floor($roCur) ? (int) $roCur : $roCur }}">
                    @endif
                </span>

                <span class="gv-scale-col gv-scale-col--goal">
                    <span class="gv-scale-lbl">{{ __('goalcanvas.v_goal') }}</span>
                    <span class="gv-scale-val">{{ $roFmt($roGoal) }}</span>
                </span>
            </div>
        </div>
        <span class="gv-mb-pct">{{ (int) round($roPct) }}%</span>
    </div>
</div>
