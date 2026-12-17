{{-- Three-part ring: one part per Getting started step, so it reads as steps, not a percentage. --}}
@php($inverse = $inverse ?? false)
<svg class="lt-help-guide__ring{{ $inverse ? ' is-inverse' : '' }}" width="{{ $size }}" height="{{ $size }}" viewBox="0 0 40 40" aria-hidden="true" focusable="false">
    <g transform="rotate(-90 20 20)" fill="none" stroke-width="5" stroke-linecap="round">
        @for ($i = 0; $i < 3; $i++)
            <circle cx="20" cy="20" r="16" class="{{ $i < $done ? 'is-on' : 'is-off' }}"
                    stroke-dasharray="25 75.53" stroke-dashoffset="{{ -($i * 33.51) - 4.2 }}" />
        @endfor
    </g>
</svg>
