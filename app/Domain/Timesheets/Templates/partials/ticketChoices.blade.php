{{--
    <option>s of the to-do lists in My Timesheet (withId) and in the window of a time entry: on the page,
    and again for each search (Hxcontrollers\TicketChoices). data-value is the project, for the
    project list next to it.
--}}
@foreach ($choices as $choice)
    @if ($withId ?? false)
        {{-- The filters keep the name they have on the page, so a plugin's format is used for searches too. --}}
        {!! sprintf(
            $tpl->dispatchTplFilter('todo_format', '<option value="%1$s" data-value="%2$s" class="project_%2$s">%1$s / %3$s</option>', [], 'leantime.domain.timesheets.templates.showMy'),
            ...$tpl->dispatchTplFilter('todo_values', [$choice->id, $choice->projectId, $tpl->escape($choice->headline)], [], 'leantime.domain.timesheets.templates.showMy')
        ) !!}
    @else
        <option class="project_{{ $choice->projectId }}" data-value="{{ $choice->projectId }}" value="{{ $choice->id }}" @selected((int) ($picked ?? 0) === (int) $choice->id)>{{ $choice->headline }}</option>
    @endif
@endforeach
@if ($more)
    <option value="more" class="lt-more-options" disabled>{{ __('input.placeholders.type_to_find_more') }}</option>
@endif
