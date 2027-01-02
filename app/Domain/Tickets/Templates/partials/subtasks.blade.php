{{--
    Subtasks as a section of the to-do window, loaded into #ticketSubtasks by Hxcontrollers\Subtasks.
    A row opens the subtask, where its dates, hours and effort are changed.
--}}
@php
    $statusTypes = array_map(fn ($label) => $label['statusType'] ?? '', $statusLabels);
    $isDone = fn ($subtask) => ($statusTypes[$subtask['status']] ?? '') === 'DONE';
    $ticketSubtasks = $ticketSubtasks ?: [];
    $doneCount = count(array_filter($ticketSubtasks, $isDone));
@endphp
{!! $tpl->displayNotification() !!}
<x-global::elements.card>
    <x-slot:title><i class="fa fa-list-check" aria-hidden="true"></i> {{ __('subtitles.subtasks') }}</x-slot:title>
    @if ($ticketSubtasks !== [])
        <x-slot:header><x-global::elements.badge>{{ sprintf(__('setup.count'), $doneCount, count($ticketSubtasks)) }}</x-global::elements.badge></x-slot:header>
        <ul class="lt-list">
            @foreach ($ticketSubtasks as $subticket)
                @php
                    // A subtask can sit in another project than its parent (moving a parent leaves its
                    // subtasks behind), so each row checks its own project, once per project.
                    $subtaskProjectId = (int) $subticket['projectId'];
                    $subtaskPermissions[$subtaskProjectId] ??= [
                        'edit' => can('tickets.edit', $subtaskProjectId),
                        'delete' => can('tickets.delete', $subtaskProjectId),
                    ];
                    $mayEdit = $subtaskPermissions[$subtaskProjectId]['edit'];
                    $facts = array_filter([
                        format($subticket['dateToFinish'])->date(),
                        (float) ($subticket['planHours'] ?? 0) > 0 ? sprintf(__('todo_window.hours_planned'), round((float) $subticket['planHours'], 2)) : '',
                    ]);
                @endphp
                <x-global::elements.list-item id="ticket_{{ $subticket['id'] }}" @class(['subtaskRowReadonly' => ! $mayEdit]) :data-lt-permitted="$mayEdit ? '' : null">
                    <x-slot:leading>
                        <x-global::forms.checkbox :id="'todo-subtask-'.$subticket['id']" :checked="$isDone($subticket)" :data-todo-subtask="$subticket['id']" :aria-label="sprintf(__('todo_window.done'), $subticket['headline'])" />
                    </x-slot:leading>
                    <x-slot:title><a href="#/tickets/showTicket/{{ $subticket['id'] }}">{{ $subticket['headline'] }}</a></x-slot:title>
                    {{ implode(' · ', $facts) }}
                    <x-slot:trailing>
                        <x-tickets::chip-status :ticket-id="$subticket['id']" :status="$subticket['status']" :labels="$statusLabels" :float="false" data-lt-dropdown-float="" />
                        @if ($subtaskPermissions[$subtaskProjectId]['delete'])
                            <x-global::actions.dropdown floating keyboard>
                                <li><a href="javascript:void(0);" class="delete" data-lt-permitted hx-delete="{{ BASE_URL }}/tickets/subtasks/delete?ticketId={{ $subticket['id'] }}&amp;parentTicket={{ $ticket->id }}" hx-target="closest #ticketSubtasks"><i class="fa fa-trash" aria-hidden="true"></i> {{ __('links.delete_todo') }}</a></li>
                            </x-global::actions.dropdown>
                        @endif
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach
        </ul>
    @endif

    @can('tickets.create', $ticket->projectId)
        <div class="lt-todo-add-subtask" data-lt-permitted>
            <x-global::actions.add-toggle for="subticket_new" :label="__('label.addSubtask')" />
            <x-global::actions.add-panel id="subticket_new">
                <form method="post" hx-post="{{ BASE_URL }}/tickets/subtasks/save?ticketId={{ $ticket->id }}" hx-target="closest #ticketSubtasks">
                    <input type="hidden" name="subtaskId" value="new" />
                    <input type="hidden" name="subtaskSave" value="1" />
                    <input type="hidden" name="dateToFinish" value="" />
                    <input type="hidden" name="status" value="3" />
                    <input type="hidden" name="sprint" value="{{ session('currentSprint') }}" />
                    <x-global::forms.text-input width="full" name="headline" :aria-label="__('label.headline')" :placeholder="__('input.placeholders.what_are_you_working_on')" />
                    <div class="lt-todo-text-actions">
                        <x-global::forms.button inputType="submit" contentRole="primary" name="quickadd" value="1">{{ __('buttons.save') }}</x-global::forms.button>
                        <x-global::forms.button inputType="button" contentRole="default" data-lt-add-close>{{ __('links.cancel') }}</x-global::forms.button>
                    </div>
                </form>
            </x-global::actions.add-panel>
        </div>
    @elsecan('tickets.view', $ticket->projectId)
        @if ($ticketSubtasks === [])<span class="lt-list-item-meta">{{ __('text.no_subtasks') }}</span>@endif
    @endcan
</x-global::elements.card>

<script>
    jQuery(document).ready(function () {
        leantime.authController.makeInputReadonly('.subtaskRowReadonly');
    });
</script>
