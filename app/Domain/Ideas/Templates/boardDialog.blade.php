@php
    $canvasTitle = $canvasTitle ?? '';
    $boardId = (int) ($currentCanvas ?? 0);
@endphp

<form action="{{ BASE_URL }}/ideas/boardDialog{{ $boardId > 0 ? '/' . $boardId : '' }}" method="post" class="formModal">
    <x-global::actions.modal-header>
        <x-slot:title><i class="fa {{ $boardId > 0 ? 'fa-pen' : 'fa-plus' }}" aria-hidden="true"></i> {{ __($boardId > 0 ? 'headlines.edit_board_name' : 'subtitles.create_new_board') }}</x-slot:title>
    </x-global::actions.modal-header>

    {!! $tpl->displayNotification() !!}

    <x-global::forms.field for="ideaBoardTitle" :label="__('label.title_new')">
        <x-global::forms.text-input width="full" name="canvastitle" id="ideaBoardTitle" value="{{ $canvasTitle }}" placeholder="{{ __('input.placeholders.enter_title_for_board') }}" />
    </x-global::forms.field>

    <div class="modal-footer">
        {{-- Which one the controller runs: a new board, or a new title for this one. --}}
        <input type="hidden" name="{{ $boardId > 0 ? 'editCanvas' : 'newCanvas' }}" value="{{ $boardId > 0 ? $boardId : 'true' }}" />
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__($boardId > 0 ? 'buttons.save_board' : 'buttons.create_board')" />
        <x-global::forms.button inputType="button" contentRole="tertiary" onclick="jQuery.nmTop().close();">{{ __('buttons.close') }}</x-global::forms.button>
    </div>
</form>
