{!! $tpl->displayNotification() !!}

<x-global::actions.modal-header>
    <x-slot:title><i class="fa fa-cog"></i> {{ __('label.calendar_settings') }}</x-slot:title>
</x-global::actions.modal-header>
<br />

{{-- Planned days: date-only plans show as all-day items unless the person turns them off --}}
<x-global::elements.section-header as="h5">{{ __('label.planned_days') }}</x-global::elements.section-header>
<form class="formModal" method="post" action="{{ BASE_URL }}/calendar/calendarSettings">
    <input type="hidden" name="savePlannedDays" value="1" />
    <label for="showPlannedDays" style="display:flex; gap:8px; align-items:flex-start;">
        <input type="checkbox" id="showPlannedDays" name="showPlannedDays" value="1" @if(!empty($showPlannedDays)) checked="checked" @endif style="margin-top:3px;" />
        <span>
            {{ __('label.show_planned_days') }}<br />
            <small class="text-muted">{{ __('text.show_planned_days_help') }}</small>
        </span>
    </label>
    <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" />
</form>
<hr style="margin: 20px 0;" />

{{-- Connected Calendars Section --}}
<x-global::elements.section-header as="h5">{{ __('label.connected_calendars') }}</x-global::elements.section-header>

@if(count($externalCalendars) > 0)
    <ul class="simpleList" style="margin-bottom: 20px;">
        @foreach($externalCalendars as $calendar)
            <li style="padding: 10px; background: var(--secondary-background); border-radius: var(--box-radius-small); margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                <span>
                    <span class="indicatorCircle" style="background-color: {{ e($calendar['colorClass']) }};"></span>
                    <strong>{{ $calendar['name'] }}</strong>
                    @if(!empty($calendar['subtitle']))
                        <br><small class="text-muted">{!! $calendar['subtitle'] !!}</small>
                    @endif
                </span>
                <span style="white-space: nowrap;">
                    @if(!empty($calendar['actions']))
                        {{-- Plugin-provided per-calendar actions --}}
                        @foreach($calendar['actions'] as $action)
                            <a href="{{ $action['url'] }}"
                               class="{{ ($action['type'] ?? 'link') === 'modal' ? 'formModal' : '' }}"
                               data-tippy-content="{{ $action['tooltip'] ?? '' }}">
                                <i class="{{ e($action['icon']) }}"></i>
                            </a>
                            &nbsp;
                        @endforeach
                    @elseif(empty($calendar['managedByPlugin']))
                        {{-- Default iCal calendar actions --}}
                        <a href="#/calendar/editExternal/{{ $calendar['id'] }}" class="formModal" data-tippy-content="{{ __('label.edit') }}" aria-label="{{ __('label.edit') }}">
                            <i class="fa fa-pen"></i>
                        </a>
                        &nbsp;
                        <a href="#/calendar/delExternalCalendar/{{ $calendar['id'] }}" class="delete" data-tippy-content="{{ __('buttons.delete') }}" aria-label="{{ __('buttons.delete') }}">
                            <i class="fa fa-trash"></i>
                        </a>
                    @endif
                </span>
            </li>
        @endforeach
    </ul>
@else
    <p class="text-muted small" style="font-style: italic;">
        {{ __('label.no_connected_calendars') }}
    </p>
    <br />
@endif

{{-- Plugin-injected sections (Google Calendar, etc.) --}}
{{-- Note: Plugin content via {!! !!} is trusted. Plugins are responsible for sanitizing their output. --}}
@foreach($pluginSections as $section)
    <hr style="margin: 20px 0;" />

    <x-global::elements.section-header as="h5">
        @if(isset($section['icon']))
            @if(($section['iconType'] ?? 'fontawesome') === 'svg')
                <span style="display: inline-block; width: 20px; height: 20px; vertical-align: middle; margin-right: 8px;">{!! $section['icon'] !!}</span>
            @else
                <i class="{{ e($section['icon']) }}" style="margin-right: 8px;"></i>
            @endif
        @endif
        {{ $section['title'] }}
    </x-global::elements.section-header>

    @if(isset($section['description']))
        <p class="text-muted small">{{ $section['description'] }}</p>
    @endif

    @if(isset($section['content']))
        {!! $section['content'] !!}
    @endif

    @if(isset($section['actions']))
        <div style="margin-top: 10px;">
            @foreach($section['actions'] as $action)
                <a href="{{ $action['url'] }}"
                   class="btn {{ $action['class'] ?? 'btn-default' }} {{ ($action['type'] ?? 'link') === 'modal' ? 'formModal' : '' }}">
                    @if(isset($action['icon']))
                        <i class="{{ e($action['icon']) }}"></i>
                    @endif
                    {{ $action['label'] }}
                </a>
            @endforeach
        </div>
    @endif
@endforeach

@dispatchEvent('afterCalendarSettings')
