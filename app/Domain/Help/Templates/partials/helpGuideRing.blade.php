{{-- Three-part ring: one part per Getting started step, so it reads as steps, not a percentage. --}}
@php($inverse = $inverse ?? false)
@php($ringGradient = 'lt-guide-ring-'.uniqid())
<svg class="lt-help-guide__ring{{ $inverse ? ' is-inverse' : '' }}" width="{{ $size }}" height="{{ $size }}" viewBox="0 0 40 40" aria-hidden="true" focusable="false">
    {{-- The logo's gradient, from the theme's two accent colours. --}}
    <defs>
        <linearGradient id="{{ $ringGradient }}" x1="0" y1="0" x2="1" y2="1">
            <stop offset="0" style="stop-color: var(--accent1, #0e76bc)" />
            <stop offset="1" style="stop-color: var(--accent2, #80b1a8)" />
        </linearGradient>
    </defs>
    <g transform="rotate(-90 20 20)" fill="none" stroke-width="5" stroke-linecap="round">
        @for ($i = 0; $i < 3; $i++)
            <circle cx="20" cy="20" r="16" class="{{ $i < $done ? 'is-on' : 'is-off' }}"
                    @if ($i < $done && ! $inverse) style="stroke: url(#{{ $ringGradient }})" @endif
                    stroke-dasharray="25 75.53" stroke-dashoffset="{{ -($i * 33.51) - 4.2 }}" />
        @endfor
    </g>
</svg>
