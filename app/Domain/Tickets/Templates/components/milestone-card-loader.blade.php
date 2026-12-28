{{--
    tickets::milestone-card-loader — a milestone card that loads its progress when it comes near the
    screen. Until then it has the size of the real card and shows the milestone's name.

    Props:
      milestoneId  int|string  The milestone.
      title        string      Milestone name.
--}}
@props([
    'milestoneId',
    'title' => '',
])

<div hx-trigger="intersect once"
     data-lt-load-near
     hx-get="{{ BASE_URL }}/hx/tickets/milestones/showCard?milestoneId={{ $milestoneId }}">
    <x-tickets::milestone-card :title="$title">
        <x-slot:progress>
            {{-- The rows of tickets::milestone-progress, so the card keeps its height on every width. --}}
            <div class="row progress-wrapper">
                <div class="col-md-7 percent-label">{{ __('label.loading_milestone') }}</div>
                <div class="col-md-5 percent-label">&nbsp;</div>
            </div>
            <div class="row">
                <div class="col-md-12"><x-global::feedback.progress style="visibility: hidden;" /></div>
            </div>
        </x-slot:progress>
    </x-tickets::milestone-card>
</div>
