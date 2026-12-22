{{--
    "Your week" panel (Controllers\ThisWeek): the signed-in person's weekly summary in a dialog.
    Sections This week (grouped by day, each day's planned count under it) / Last week / plugin
    sections, built like the "Coming up" panel and using its styles. Quiet colors only: no red,
    no "overdue", no comparisons.

    To-dos have no icon: an empty square read as a checkbox that did nothing. Milestones and
    projects keep theirs, and finished items get a plain check mark.
--}}
@php
    $icons = [
        'milestone' => 'fa-solid fa-diamond',
        'project' => 'fa-regular fa-flag',
        'done' => 'fa-solid fa-check',
    ];
@endphp

<x-global::actions.modal-header :title="__('reminders.weekly_title')" :description="__('reminders.weekly_panel_intro')" />

<div class="lt-coming-up lt-your-week">
    @if ($panel['isEmpty'])
        <p class="lt-coming-up-empty">{{ __('reminders.weekly_panel_empty') }}</p>
    @endif

    @foreach ($panel['sections'] as $section)
        <section class="lt-coming-up-section" aria-labelledby="thisWeek-{{ $section['key'] }}">
            <h5 id="thisWeek-{{ $section['key'] }}" class="lt-coming-up-heading">{{ $section['label'] }}</h5>
            @foreach ($section['days'] ?? [] as $day)
                <div class="lt-your-week-day" data-day="{{ $day['key'] }}">
                    <h6 class="lt-your-week-day-label">
                        {{ $day['label'] }}
                        @if ($day['planned'] !== null)
                            <span class="lt-your-week-planned">{{ $day['planned'] }}</span>
                        @endif
                    </h6>
                    @if ($day['items'] !== [])
                        @include('notifications::partials.thisWeekRows', ['rows' => $day['items'], 'icons' => $icons])
                    @endif
                </div>
            @endforeach
            @if ($section['items'] !== [])
                @include('notifications::partials.thisWeekRows', ['rows' => $section['items'], 'icons' => $icons])
            @endif
            @foreach ($section['notes'] as $note)
                <p class="lt-coming-up-note">{{ $note }}</p>
            @endforeach
            @if ($section['link'])
                <p class="lt-coming-up-note"><a href="{{ $section['link']['url'] }}">{{ $section['link']['label'] }}</a></p>
            @endif
        </section>
    @endforeach
</div>

<div class="lt-coming-up-footer">
    <span>{{ $weeklyOn ? sprintf(__('reminders.weekly_panel_footer_on'), $weeklyDay, $weeklyTime) : __('reminders.weekly_panel_footer_off') }}</span>
    <a href="{{ BASE_URL }}/users/editOwn#notifications">{{ __('reminders.panel_footer_link') }}</a>
</div>
