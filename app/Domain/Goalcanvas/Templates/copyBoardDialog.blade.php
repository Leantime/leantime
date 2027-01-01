<x-global::actions.modal-header>
    <x-slot:title><i class="fa fa-clone" aria-hidden="true"></i> {{ __('subtitle.clone_board') }}</x-slot:title>
</x-global::actions.modal-header>
<form method="post" action="{{ BASE_URL }}/goalcanvas/copyBoard/{{ $board['id'] }}">
    <x-global::forms.field for="copyBoardTitle" :label="__('label.goal_description')" :help="__('text.goal.copy_board')">
        <x-global::forms.text-input width="full" name="title" id="copyBoardTitle" required aria-describedby="copyBoardTitle-help"
            value="{{ __('label.copy_of') }} {{ $board['title'] }}" />
    </x-global::forms.field>
    <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.clone')" />
</form>
