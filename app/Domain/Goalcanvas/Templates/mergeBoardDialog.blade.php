<x-global::actions.modal-header>
    <x-slot:title><i class="fa fa-object-group" aria-hidden="true"></i> {{ __('subtitle.merge_board') }}</x-slot:title>
</x-global::actions.modal-header>
@if ($otherBoards === [])
    <p>{{ __('text.goal.merge_no_other_board') }}</p>
@else
    <form method="post" action="{{ BASE_URL }}/goalcanvas/mergeBoard/{{ $board['id'] }}">
        <x-global::forms.field for="mergeBoardSource" :label="sprintf(__('label.goal.merge_board'), $board['title'])" :help="__('text.goal.merge_board')">
            <x-global::forms.select name="sourceBoard" id="mergeBoardSource" width="full" aria-describedby="mergeBoardSource-help">
                @foreach ($otherBoards as $otherBoard)
                    <option value="{{ $otherBoard['id'] }}">{{ $otherBoard['title'] }}</option>
                @endforeach
            </x-global::forms.select>
        </x-global::forms.field>
        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.merge')" />
    </form>
@endif
