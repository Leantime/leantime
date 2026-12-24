@extends($layout)

@section('content')

@php
    $values = $values ?? [];
@endphp

{!! $tpl->displayNotification() !!}

<x-global::actions.modal-header>
    <x-slot:title>{!! __('subtitles.event') !!}</x-slot:title>
</x-global::actions.modal-header>
<form action="{{ BASE_URL }}/calendar/editEvent/{{ $values['id'] }}" method="post" class="formModal">

    @dispatchEvent('afterFormOpen')

    <x-global::forms.field for="description" :label="__('label.title')">
        <x-global::forms.text-input id="description" name="description" value="{{ $values['description'] }}" />
    </x-global::forms.field>

    <x-global::forms.field for="event_date_from" :label="__('label.start_date')">
        <x-global::forms.date-picker id="event_date_from" name="dateFrom" range="from" rangeGroup="event" :value="format($values['dateFrom'])->date()" />
    </x-global::forms.field>

    <x-global::forms.field for="event_time_from" :label="__('label.start_time')">
        <x-global::forms.text-input type="time" width="sm" id="event_time_from" name="timeFrom" value="{{ format($values['dateFrom'])->time24() }}" />
    </x-global::forms.field>

    <x-global::forms.field for="event_date_to" :label="__('label.end_date')">
        <x-global::forms.date-picker id="event_date_to" name="dateTo" range="to" rangeGroup="event" :value="format($values['dateTo'])->date()" />
    </x-global::forms.field>

    <x-global::forms.field for="event_time_to" :label="__('label.end_time')">
        <x-global::forms.text-input type="time" width="sm" id="event_time_to" name="timeTo" value="{{ format($values['dateTo'])->time24() }}" />
    </x-global::forms.field>

    <x-global::forms.checkbox variant="toggle" id="allDay" name="allDay" value="on"
        :checked="$values['allDay'] === 'true'">{!! __('label.all_day') !!}</x-global::forms.checkbox>

    @dispatchEvent('beforeSubmitButton')

    <div class="clear"></div>
    <br />
    <x-global::forms.button tag="a" link="{{ BASE_URL }}/calendar/delEvent/{{ (int) $_GET['id'] }}" class="formModal delete right" state="danger" variant="outline"><i class="fa fa-trash"></i> {!! __('links.delete') !!}</x-global::forms.button>
    <input type="hidden" value="1" name="save" />
    <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="saveEvent" id="save" />

    <div class="clear"></div>

    @dispatchEvent('beforeFormClose')

</form>

@endsection
