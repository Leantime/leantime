{{--
    tickets::milestone-card-loader — a milestone card that loads its progress when it comes near the
    screen. Until then it has the size of the real card.

    Props:
      milestoneId  int|string   The milestone.
      title        string|null  Milestone name. With a name the card shows it as a link right away and only
                                the progress loads. Leave it out on boards that can hold a milestone of another
                                project: the name then comes with the card.
--}}
@props([
    'milestoneId',
    'title' => null,
])

@php($named = $title !== null)

<div @if (! $named) hx-trigger="intersect once" data-lt-load-near hx-get="{{ BASE_URL }}/hx/tickets/milestones/showCard?milestoneId={{ $milestoneId }}" @endif>
    <x-tickets::milestone-card :title="$named ? $title : html_entity_decode('&nbsp;')" :href="$named ? BASE_URL.'/tickets/showKanban?milestone='.$milestoneId : null">
        <x-slot:progress>
            {{-- The rows of tickets::milestone-progress, so the card keeps its height on every width. --}}
            <div @if ($named) hx-trigger="intersect once" data-lt-load-near hx-get="{{ BASE_URL }}/hx/tickets/milestones/progress?milestoneId={{ $milestoneId }}" @endif>
                <div class="row progress-wrapper">
                    <div class="col-md-7 percent-label">{{ __('label.loading_milestone') }}</div>
                    <div class="col-md-5 percent-label">&nbsp;</div>
                </div>
                <div class="row">
                    <div class="col-md-12"><x-global::feedback.progress style="visibility: hidden;" /></div>
                </div>
            </div>
        </x-slot:progress>
    </x-tickets::milestone-card>
</div>
