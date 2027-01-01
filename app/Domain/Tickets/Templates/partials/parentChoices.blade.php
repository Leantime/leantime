{{-- <option>s for the "Related to" list: on the page, and again for each search (ParentChoices). --}}
@foreach ($choices as $choice)
    <option value="{{ $choice->id }}" @selected((int) ($picked ?? 0) === (int) $choice->id)>{{ $tpl->escape($choice->headline) }}</option>
@endforeach
@if ($more)
    <option value="more" class="lt-more-options" disabled>{{ __('input.placeholders.type_to_find_more') }}</option>
@endif
