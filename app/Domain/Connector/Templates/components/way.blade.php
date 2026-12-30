{{--
    connector::way — one way to bring data in or take it out, on the Import & export page.

    Props:
      title  string  What it is ("From another tool").
      image  string  A drawing from dist/images/svg. A plugin's own picture goes in the `picture` slot.
      best   string  When to pick this one, after "Best if".

    Slots:
      default  One sentence, and anything to pick from.
      picture  Replaces the drawing.
      action   The button, or a form with it. It sits at the bottom, so the buttons of a row line up.
--}}
@props(['title', 'image' => null, 'best' => null])

<x-global::elements.card {{ $attributes->class(['lt-way']) }}>
    <div class="lt-way-picture" aria-hidden="true">
        @isset($picture)
            {{ $picture }}
        @else
            <x-global::undrawSvg :image="$image" maxWidth="180px" maxHeight="120px" />
        @endisset
    </div>
    <h2 class="lt-way-title">{{ $title }}</h2>
    <div class="lt-way-text">{{ $slot }}</div>
    @if ($best)
        <p class="lt-way-text lt-way-best"><strong>{{ __('label.best_if') }}</strong> {{ $best }}</p>
    @endif
    @isset($action)
        <div class="lt-way-action">{{ $action }}</div>
    @endisset
</x-global::elements.card>
