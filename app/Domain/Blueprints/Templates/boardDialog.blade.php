@php
    $canvasTitle = $canvasTitle ?? '';
    $canvasSlug = $canvasSlug ?? '';
    $boardId = (int) ($currentCanvas ?? 0);
@endphp

<form action="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/boardDialog{{ $boardId > 0 ? '/' . $boardId : '' }}" method="post" class="formModal">
    <x-global::actions.modal-header>
    <x-slot:title><i class='fa {{ $boardId > 0 ? 'fa-pen' : 'fa-plus' }}'></i> {!! $boardId > 0 ? __('headlines.edit_board_name') : __('subtitles.create_new_board') !!}</x-slot:title>
</x-global::actions.modal-header>
    <div class="modal-body">
        {!! $tpl->displayNotification() !!}
        <x-global::forms.field for="canvastitle" :label="__('label.title_new')">
            <x-global::forms.text-input width="full" name="canvastitle" id="canvastitle" value="{{ $canvasTitle }}" placeholder="{{ __('input.placeholders.enter_title_for_board') }}" />
        </x-global::forms.field>
    </div>
    <div class="modal-footer">
        @if($boardId > 0)
            <input type="hidden" name="editCanvas" value="{{ $boardId }}">
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save_board')" name="editCanvas" />
        @else
            <input type="hidden" name="newCanvas" value="true">
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.create_board')" name="newCanvas" />
        @endif
        <x-global::forms.button inputType="button" contentRole="tertiary" onclick="jQuery.nmTop().close();">{!! __('buttons.close') !!}</x-global::forms.button>
    </div>
</form>
