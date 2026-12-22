@props([
    'contentRole' => '',          // ''(none) | default | primary | secondary | tertiary(=ghost) | accent | link
    'state' => '',                // info | warning | danger | success
    'scale' => '',                // xs | s | m | l | xl
    'variant' => '',              // 'outline' = outline style (btn-outline / btn-{state}-outline)
    'tag' => 'button',            // a | button | input  (the polymorphic element)
    'link' => null,               // href, when tag="a"; null => emit no href (e.g. <a onclick> with no href)
    'inputType' => null,          // submit | button | reset, when tag="button"/"input" (default below)
    'leadingVisual' => '',        // icon class, e.g. "fa fa-plus"
    'trailingVisual' => '',       // icon class
    'labelText' => '',            // text label; falls back to the slot
    'icon' => '',                 // icon-only button: Font Awesome classes; needs ariaLabel
    'ariaLabel' => '',            // accessible name; on an icon-only button also its tooltip
])

{{--
    forms.button — NO-OP button.

    Renders the exact Bootstrap/forms.css classes the app uses TODAY (btn, btn-primary,
    btn-danger, btn-small, …) so there is zero visual change. Call-sites are written against
    the canonical prop vocabulary (contentRole/state/scale); at design time ONLY the maps
    below + the CSS change, restyling every button from one place. See COMPONENTS.md.

    Migration cheatsheet (today's class -> prop):
      btn-primary -> contentRole="primary"      btn-default     -> contentRole="default"
      btn-secondary -> contentRole="secondary"  btn-transparent -> contentRole="ghost"
      btn-link    -> contentRole="link"         btn-danger/info/success/warning -> state="…"
      btn-small/btn-large -> scale="s"/"l"      extra classes -> pass as class="…"
      btn-sm / btn-xs (Bootstrap 3, unstyled here) -> scale="s"
    Icon-only (⋮, ×, row actions): icon="fa fa-pen" ariaLabel="Edit" → a square button, no text.
      ariaLabel is required (render throws without it); a <button> defaults to type="button"
      (pass inputType="submit" for an icon submit).
    ariaLabel without icon: names a button whose slot has no words (an icon plus a dot or badge
      that `icon` can't carry). Only aria-label is added; any tooltip stays the caller's.
    JS-coupled buttons (.dropdown-toggle) are migrated in the dropdown phase, not here.
--}}
@php
    // Role carries the emphasis AND its default look:
    //   primary = filled, secondary = outline, tertiary/ghost = transparent (low-chrome).
    // (variant="outline" is only needed to force outline on a non-secondary role, e.g. state+outline.)
    $roleClass = match ($contentRole) {
        'primary' => 'btn-primary',
        'secondary' => 'btn-outline',
        'default' => 'btn-default',
        'tertiary', 'ghost' => 'btn-transparent',
        'accent' => 'btn-primary',
        'link' => 'btn-link',
        default => '',
    };

    // State color is mutually exclusive with the role color today (a danger button is
    // `btn btn-danger`, not `btn-primary btn-danger`). If a state is given, it wins.
    $stateClass = match ($state) {
        'danger' => 'btn-danger',
        'warning' => 'btn-warning',
        'success' => 'btn-success',
        'info' => 'btn-info',
        default => '',
    };

    $scaleClass = match ($scale) {
        'xs', 's', 'sm' => 'btn-small',
        'l', 'lg', 'xl' => 'btn-large',
        default => '',
    };

    // variant="outline" selects the outline button style — btn-outline, or btn-{state}-outline
    // (e.g. btn-danger-outline). This is the same style the edit-ticket save / "Save & Close"
    // buttons use. Outline overrides the role color.
    if ($variant === 'outline') {
        // Only build btn-{state}-outline for a VALIDATED state (so state="default" -> btn-outline,
        // never btn-default-outline). $stateClass is '' for default/unknown states.
        $colorClass = $stateClass !== '' ? 'btn-'.$state.'-outline' : 'btn-outline';
    } else {
        $colorClass = $stateClass !== '' ? $stateClass : $roleClass;
    }
    $isIconOnly = $icon !== '';
    // An icon-only control has no visible text, so it must be named; fail loudly at render
    // instead of shipping an unnamed button.
    if ($isIconOnly && trim($ariaLabel) === '' && trim((string) $attributes->get('aria-label', '')) === '') {
        throw new \InvalidArgumentException('forms.button: an icon-only button (icon="'.$icon.'") needs ariaLabel.');
    }
    // Icon-only buttons are row actions, close and expand controls: never an accidental form submit.
    if ($isIconOnly && $tag === 'button' && $inputType === null) {
        $inputType = 'button';
    }
    $classes = trim('btn '.$colorClass.' '.$scaleClass.($isIconOnly ? ' btn-icon' : ''));
    $iconAttributes = $ariaLabel === '' ? [] : ($isIconOnly ? ['aria-label' => $ariaLabel, 'data-tippy-content' => $ariaLabel] : ['aria-label' => $ariaLabel]);

    // Inner content: leading icon + (labelText or slot) + trailing icon, matching the
    // hand-written "<i class="fa …"></i> Label" markup buttons use today.
    $hasLabel = trim($labelText) !== '';
@endphp

@if ($tag === 'input')
    <input
        type="{{ $inputType ?? 'submit' }}"
        value="{{ $hasLabel ? $labelText : trim($slot) }}"
        {{ $attributes->merge(['class' => $classes]) }}
    />
@elseif ($tag === 'a')
    {{-- emit href only when a link is given, so <a onclick> without href stays href-less --}}
    <a {{ $attributes->merge(['class' => $classes] + ($link !== null ? ['href' => $link] : []) + $iconAttributes) }}>
        @if ($isIconOnly)<i class="{{ $icon }}" aria-hidden="true"></i>@else
        @if ($leadingVisual)<i class="{{ $leadingVisual }}"></i> @endif{{ $hasLabel ? $labelText : $slot }}@if ($trailingVisual) <i class="{{ $trailingVisual }}"></i>@endif
        @endif
    </a>
@else
    {{-- Bare <button> emits NO type so the native default (submit inside a form) is preserved;
         pass inputType only when the source had an explicit type. --}}
    <button @if ($inputType !== null) type="{{ $inputType }}" @endif {{ $attributes->merge(['class' => $classes] + $iconAttributes) }}>
        @if ($isIconOnly)<i class="{{ $icon }}" aria-hidden="true"></i>@else
        @if ($leadingVisual)<i class="{{ $leadingVisual }}"></i> @endif{{ $hasLabel ? $labelText : $slot }}@if ($trailingVisual) <i class="{{ $trailingVisual }}"></i>@endif
        @endif
    </button>
@endif
