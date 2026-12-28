{{--
    One status in Project settings → Statuses. Also the template for a new one (key XXNEWKEYXX).
    Ids, field names and the classes statusList, labelKey, sorter and colorChosen belong to projectsController.
--}}
@php
    $isArchive = (string) $key === '-1';
    $colors = [
        'label-purple' => 'purple', 'label-pink' => 'pink', 'label-darker-blue' => 'darker-blue', 'label-info' => 'dark-blue',
        'label-blue' => 'blue', 'label-dark-green' => 'dark-green', 'label-success' => 'green', 'label-warning' => 'yellow',
        'label-brown' => 'brown', 'label-danger' => 'dark-red', 'label-important' => 'red', 'label-default' => 'grey',
    ];
    $types = ['NEW' => 'status.new', 'INPROGRESS' => 'status.in_progress', 'DONE' => 'status.done', 'NONE' => 'status.dont_report'];
@endphp
<x-global::elements.list-item as="div" edge="status" :statusClass="$status['class']" class="statusList" id="todostatus-{{ $key }}">
    <x-slot:title>
        <div class="lt-settings-status">
            <input type="hidden" name="labelKeys[]" id="labelKey-{{ $key }}" class="labelKey" value="{{ $key }}" />
            <div class="lt-settings-status-order sortHandle">
                <i class="fa fa-grip-vertical" aria-hidden="true"></i>
                <x-global::forms.text-input name="labelSort-{{ $key }}" class="sorter" id="labelSort-{{ $key }}" value="{{ $status['sortKey'] }}" aria-label="{{ __('label.sortindex') }}" />
            </div>
            <x-global::forms.text-input name="label-{{ $key }}" class="lt-settings-status-name" id="label-{{ $key }}" value="{{ $status['name'] }}" :readonly="$isArchive" aria-label="{{ __('label.name') }}" />
            <div class="lt-settings-status-color">
                <span class="lt-settings-status-label" aria-hidden="true">{{ __('label.color') }}</span>
                <x-global::forms.select name="labelClass-{{ $key }}" id="labelClass-{{ $key }}" class="colorChosen" enhanced :search="false" aria-label="{{ __('label.color') }}">
                    @foreach ($colors as $colorClass => $colorName)
                        <x-global::forms.select.option value="{{ $colorClass }}" color-class="{{ $colorClass }}" :selected="$status['class'] == $colorClass">{!! __('label.'.$colorName) !!}</x-global::forms.select.option>
                    @endforeach
                </x-global::forms.select>
            </div>
            <div class="lt-settings-status-type">
                <span class="lt-settings-status-label" aria-hidden="true">{{ __('label.reportType') }}</span>
                <x-global::forms.button-group name="labelType-{{ $key }}" :label="__('label.reportType')">
                    @foreach ($types as $typeKey => $typeLabel)
                        <x-global::forms.button-group.option :value="$typeKey" :id="'labelType-'.$key.'-'.$typeKey" :checked="$status['statusType'] == $typeKey">{!! __($typeLabel) !!}</x-global::forms.button-group.option>
                    @endforeach
                </x-global::forms.button-group>
            </div>
            <div class="lt-settings-status-board">
                <span class="lt-settings-status-label" aria-hidden="true">{{ __('label.board') }}</span>
                <x-global::forms.checkbox variant="toggle" name="labelKanbanCol-{{ $key }}" id="labelKanbanCol-{{ $key }}" value="on" :checked="(bool) $status['kanbanCol']" aria-label="{{ __('label.showInKanban') }}" />
            </div>
            <div class="lt-settings-status-remove">
                @if ($isArchive)
                    <i class="fa fa-lock" role="img" aria-label="{{ ltrim(__('text.archive_status_protected'), '* ') }}" data-tippy-content="{{ ltrim(__('text.archive_status_protected'), '* ') }}"></i>
                @else
                    <a href="javascript:void(0);" onclick="leantime.projectsController.removeStatus('{{ $key }}')" class="delete" aria-label="{{ __('buttons.remove') }}"><span class="fa fa-trash" aria-hidden="true"></span></a>
                @endif
            </div>
        </div>
    </x-slot:title>
</x-global::elements.list-item>
