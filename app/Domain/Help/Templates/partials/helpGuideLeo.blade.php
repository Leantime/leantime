{{--
    Leo's head on the Guide button. His own outline is the progress ring: one part per Getting
    started step ($total: three, or fewer when the person may not do them all), filling with the
    accent gradient; a single full gradient ring when there are no steps left. Drawn inline, so it is sharp at any size and needs no image request.
--}}
@php($steps = $steps ?? false)
@php($done = $done ?? 0)
@php($total = max(1, $total ?? 3))
@php($part = 94.25 / $total)
@php($plain = $plain ?? false)
<svg class="{{ $plain ? 'lt-help-guide__leo is-plain' : 'lt-help-guide__ring lt-help-guide__leo' }}{{ (! $steps || $done >= $total) ? ' is-complete' : '' }}"
     width="{{ $plain ? 22 : 40 }}" height="{{ $plain ? 18 : 33 }}" viewBox="0 0 48 40" aria-hidden="true" focusable="false">
    <defs>
        <linearGradient id="lt-guide-leo-gradient" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0.2" style="stop-color: var(--accent1)" />
            <stop offset="1" style="stop-color: var(--accent2)" />
        </linearGradient>
    </defs>
    <circle class="lt-help-guide__leo-ear" cx="9" cy="20" r="6.5" />
    <circle class="lt-help-guide__leo-ear" cx="39" cy="20" r="6.5" />
    <circle class="lt-help-guide__leo-head" cx="24" cy="20" r="15" />
    <g class="lt-help-guide__leo-steps" transform="rotate(-90 24 20)" fill="none" stroke-width="3" stroke-linecap="round">
        @for ($i = 0; $i < $total; $i++)
            <circle cx="24" cy="20" r="15" class="{{ $i < $done ? 'is-on' : 'is-off' }}"
                    stroke-dasharray="{{ round($part - 3.92, 2) }} {{ round(98.17 - $part, 2) }}" stroke-dashoffset="{{ round(-$i * $part - 1.95, 2) }}" />
        @endfor
    </g>
    <circle class="lt-help-guide__leo-full" cx="24" cy="20" r="15" fill="none" stroke-width="3" />
    <rect class="lt-help-guide__leo-visor" x="13" y="16.5" width="22" height="7" rx="3.5" />
    <circle class="lt-help-guide__leo-eye" cx="18.5" cy="20" r="1.5" />
    <circle class="lt-help-guide__leo-eye" cx="29.5" cy="20" r="1.5" />
</svg>
