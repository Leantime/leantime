{{-- Timeline settings behind the gear in the page header, as on the To-Do board (kanbanViewMenu). Each
     change saves at once and the page loads again, because the chart is drawn from the page's data. The
     timeframe only redraws the chart: ticketsController binds #ganttTimeControl, saves it, and keeps its
     change away from the form around it. --}}
@php
    $timeframes = ['Day' => __('buttons.day'), 'Week' => __('buttons.week'), 'Month' => __('buttons.month')];
@endphp

<x-global::actions.dropdown variant="header-menu" menu-as="div" menu-class="pull-right tw-p-3" menu-style="min-width:250px;" keep-open class="timelineViewMenu">
    <x-slot:trigger data-tippy-content="{{ __('label.timeline_settings') }}" aria-label="{{ __('label.timeline_settings') }}">
        <span class="fa fa-cog" aria-hidden="true"></span>
    </x-slot:trigger>
    <form hx-post="{{ BASE_URL }}/hx/tickets/timelineView/save" hx-trigger="change delay:400ms" hx-sync="this:replace" hx-swap="none" data-lt-autosave>
        <input type="hidden" name="projectId" value="{{ (int) session('currentProject') }}" />

        <div role="group" aria-labelledby="timelineShowLabel">
            <div class="tw-font-bold tw-mb-1" id="timelineShowLabel">{{ __('label.timeline_show') }}</div>
            @foreach (\Leantime\Domain\Tickets\Services\TimelineViewSettings::SHOW_OPTIONS as $option)
                <div>
                    <x-global::forms.radio name="show" :value="$option" :id="'timelineShow-'.$option" :checked="$timelineView['show'] === $option">{{ __('label.timeline_show_'.$option) }}</x-global::forms.radio>
                </div>
            @endforeach
        </div>

        <div role="group" aria-labelledby="timelineTimeframeLabel" id="ganttTimeControl">
            <div class="tw-font-bold tw-mb-1 tw-mt-2" id="timelineTimeframeLabel">{{ __('buttons.timeframe') }}</div>
            @foreach ($timeframes as $timeframe => $label)
                <div>
                    <x-global::forms.radio name="timeframe" :value="$timeframe" :id="'timelineTimeframe-'.$timeframe" :checked="$roadmapView === $timeframe">{{ $label }}</x-global::forms.radio>
                </div>
            @endforeach
        </div>

        <div role="group" aria-labelledby="timelineAlsoLabel">
            <div class="tw-font-bold tw-mb-1 tw-mt-2" id="timelineAlsoLabel">{{ __('label.timeline_also_show') }}</div>
            <div>
                <x-global::forms.checkbox name="finished" value="1" id="timelineFinished" :checked="$timelineView['finished']">{{ __('label.timeline_finished') }}</x-global::forms.checkbox>
            </div>
            <div>
                <x-global::forms.checkbox name="lines" value="1" id="timelineLines" :checked="$timelineView['lines']">{{ __('label.timeline_lines') }}</x-global::forms.checkbox>
            </div>
        </div>
    </form>
</x-global::actions.dropdown>
