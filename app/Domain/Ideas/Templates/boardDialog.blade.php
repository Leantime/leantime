@php
    $canvasTitle = $canvasTitle ?? '';
    $boardId = (int) ($currentCanvas ?? 0);
@endphp

<form action="{{ BASE_URL }}/ideas/boardDialog{{ $boardId > 0 ? '/' . $boardId : '' }}" method="post" class="formModal">
    <x-global::actions.modal-header :icon="$boardId > 0 ? 'fa fa-pen' : 'fa fa-plus'"
        :title="__($boardId > 0 ? 'headlines.edit_board_name' : 'subtitles.create_new_board')" />

    {!! $tpl->displayNotification() !!}

    <x-global::forms.field for="ideaBoardTitle" :label="__('label.title_new')">
        <x-global::forms.text-input width="full" name="canvastitle" id="ideaBoardTitle" value="{{ $canvasTitle }}" placeholder="{{ __('input.placeholders.enter_title_for_board') }}" />
    </x-global::forms.field>

    <div class="modal-footer">
        {{-- Which one the controller runs: a new board, or a new title for this one. --}}
        <input type="hidden" name="{{ $boardId > 0 ? 'editCanvas' : 'newCanvas' }}" value="{{ $boardId > 0 ? $boardId : 'true' }}" />
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__($boardId > 0 ? 'buttons.save_board' : 'buttons.create_board')" />
    </div>
</form>

@if (($justCreated ?? false) && $boardId > 0)
    <script>
        // The page behind this window may have another board in its address. Closing the window loads
        // the page from its address again, so point it to the new board.
        (function () {
            var page = window.location.pathname.match(/^.*\/ideas\/(?:showBoards|advancedBoards)(?=\/|$)/);
            if (page) {
                window.history.replaceState(null, document.title, page[0] + '/{{ $boardId }}' + window.location.hash);
            }
        })();
    </script>
@endif
