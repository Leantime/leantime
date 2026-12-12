{{--
    tickets::milestone-card — a milestone as a card: its name, due date, percent done and progress bar.

    Props:
      title        string       Milestone name.
      href         string|null  Where the name links to (the milestone's board). Null for a card that shows
                                how a milestone will look before it exists (the import preview): plain text.
      due          mixed        Due date (database date string or Carbon). Empty shows "no date".
      percentDone  float        0–100.
      color        string|null  Bar colour as hex without '#' ('1b75bb'), or 'default'/null for the theme.
      noText       bool         Only the bar, without the due date and percent line.

    Slots:
      progress  Replaces the due date, percent and bar (the hx partial wraps them in its 'progress' fragment).
      default   More content under the bar, e.g. the milestone's to-dos in the import preview.

    Anything else (class, data-*) passes through to the card.
--}}
@props([
    'title' => '',
    'href' => null,
    'due' => null,
    'percentDone' => 0,
    'color' => null,
    'noText' => false,
])

<x-global::elements.card compact {{ $attributes->class(['ticketBox', 'fixed', 'milestoneCard']) }}>
    <div class="row">
        <div class="col-md-8" style="margin-bottom:5px;">
            <strong>
                @if ($href)
                    <a href="{{ $href }}">{{ $title }}</a>
                @else
                    {{ $title }}
                @endif
            </strong>
        </div>
        <div class="col-md-4 align-right">
        </div>
    </div>
    @isset($progress)
        {{ $progress }}
    @else
        <x-tickets::milestone-progress :due="$due" :percentDone="$percentDone" :color="$color" :noText="$noText" />
    @endisset
    {{ $slot }}
</x-global::elements.card>
