{{--
    Takes a row out of the to-do window's Details again: empties it and puts it back under "Add Field"
    (todoWindow.js, [data-todo-remove]). Like everything there it is saved with Save.
    A row with a chip says what the empty chip holds: `value` and `text`.
--}}
@if ($canEdit)
    <x-global::forms.button inputType="button" class="lt-todo-remove" icon="fa fa-xmark" contentRole="ghost" scale="s" data-todo-remove="{{ $row }}"
        :ariaLabel="__('buttons.remove').': '.$addLabels[$row]" :title="__('buttons.remove')" :data-value="$value ?? null" :data-label="$text ?? null" />
@endif
