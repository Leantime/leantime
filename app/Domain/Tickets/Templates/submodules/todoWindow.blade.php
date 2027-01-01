{{--
    The to-do window: one page without tabs, for adding and editing.
    Included by showTicketModal and newTicketModal, which keep the plugin events' names
    (leantime.domain.tickets.templates.showTicketModal.*).

    Editing: details save when they're picked, title and description with their own Save. There is no form
    around the window, so the comments, time and plugin forms stay forms of their own.
    Adding: everything sits in one form and nothing is saved before Save.

    Behaviour: Tickets/Js/todoWindow.js. Look: public/assets/css/components/todo-window.css.
--}}
@php
    $isNew = empty($ticket->id);
    $todoProjectId = $ticket->projectId ?: null;
    $canEdit = $isNew ? can('tickets.create', $todoProjectId) : can('tickets.edit', $todoProjectId);
    $onTheClock = $onTheClock ?? false;
    $currentMilestone = collect($milestones ?: [])->first(fn ($row) => (string) $row->id === (string) $ticket->milestoneid);
    $windowUrl = BASE_URL.($isNew ? '/tickets/newTicket' : '/tickets/showTicket/'.$ticket->id);
    $savedTitle = (string) $ticket->headline;
@endphp

<div class="lt-todo-window{{ $isNew ? ' lt-todo-window--new' : '' }}" data-todo-window="{{ $isNew ? 'new' : $ticket->id }}" data-todo-url="{{ $windowUrl }}" data-todo-bad-date="{{ __('todo_window.bad_date') }}">
@if ($isNew)
{{-- Closed without saving, the title and description come back next time (core/unsavedText.js). --}}
<form class="formModal" action="{{ $windowUrl }}" method="post" data-todo-form
    data-lt-unsaved-text="todo:{{ session('userdata.id') }}:{{ session('currentProject') }}" data-lt-saved-marker="/tickets/showTicket/">
    <input type="hidden" name="saveTicket" value="1" />
    <input type="hidden" name="saveAndCloseTicket" value="0" data-todo-save-and-close />
@endif

    <x-global::actions.modal-header band>
        <x-slot:eyebrow>
            <span data-todo-section="crumb">
                {{-- Project and milestone have their own rows in Details. --}}
                @if ($isNew)
                    <i class="fa fa-plus" aria-hidden="true"></i> {{ __('headlines.new_to_do') }}
                @else
                    <i class="fa {{ $todoTypeIcons[strtolower($ticket->type ?: 'task')] ?? 'fa-square-check' }}" aria-hidden="true"></i>
                    @if ($ticket->dependingTicketId > 0)
                        <a href="#/tickets/showTicket/{{ $ticket->dependingTicketId }}" class="lt-modal-parent">{{ $ticket->parentHeadline }}</a> <span class="lt-modal-parent" aria-hidden="true">›</span>
                    @endif
                    {{ __('label.'.strtolower($ticket->type ?: 'task')) }} #{{ $ticket->id }}
                @endif
            </span>
        </x-slot:eyebrow>

        <x-slot:title><span data-todo-title-text>{{ $isNew ? __('headlines.new_to_do') : $savedTitle }}</span></x-slot:title>

        @if (! $isNew)
            {{-- tickets.view opens the menu for "Your reminders"; every other item keeps its own check. --}}
            @canany(['tickets.view', 'tickets.edit', 'tickets.delete'], $todoProjectId)
                <x-slot:actions>
                    @canany(['tickets.edit', 'tickets.delete'], $todoProjectId)
                        <li class="nav-header">{{ __('subtitles.todo') }}</li>
                    @endcanany
                    @can('tickets.edit', $todoProjectId)
                        <li><a href="#/tickets/moveTicket/{{ $ticket->id }}" class="moveTicketModal sprintModal ticketModal"><i class="fa-solid fa-arrow-right-arrow-left" aria-hidden="true"></i> {{ __('links.move_todo') }}</a></li>
                    @endcan
                    @can('tickets.delete', $todoProjectId)
                        <li><a href="#/tickets/delTicket/{{ $ticket->id }}" class="delete" data-lt-permitted><i class="fa fa-trash" aria-hidden="true"></i> {{ __('links.delete_todo') }}</a></li>
                    @endcan
                    @if ($ticket->type !== 'milestone')
                        {{-- Your own reminders for this to-do; the choices save inside this menu. --}}
                        @can('tickets.view', $todoProjectId)
                            @include('notifications::partials.taskReminderMenuMount', ['ticketId' => $ticket->id])
                        @endcan
                    @endif
                </x-slot:actions>
            @endcanany
        @endif

        <x-slot:below>
            {{-- One line: the title over the left column, status and timer over Details. --}}
            <div class="lt-todo-band{{ $canEdit ? '' : ' lt-todo-band--read' }}">
                <div class="lt-todo-band-title">
                    @if ($canEdit)
                        @if ($isNew)
                            <x-global::forms.title-field multiline name="headline" :value="$savedTitle" required autofocus autocomplete="off" data-todo-title
                                :aria-label="__('label.title')" :placeholder="__('todo_window.title_placeholder')" />
                            <p class="lt-field-help lt-todo-unsaved" role="status" data-lt-unsaved-notice hidden>
                                {{ __('text.unsaved_text_is_back') }}
                                <a href="javascript:void(0);" role="button" data-lt-unsaved-clear>{{ __('buttons.clear_unsaved_text') }}</a>
                            </p>
                        @else
                            <form data-todo-text="headline">
                                <x-global::forms.title-field multiline name="headline" :value="$savedTitle" required autocomplete="off" data-todo-title
                                    :aria-label="__('label.title')" :placeholder="__('todo_window.title_placeholder')" />
                                <div class="lt-todo-text-actions" data-todo-text-actions hidden>
                                    <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.save') }}</x-global::forms.button>
                                    <x-global::forms.button inputType="button" contentRole="default" data-todo-text-cancel>{{ __('links.cancel') }}</x-global::forms.button>
                                </div>
                            </form>
                        @endif
                    @endif
                </div>

                <div class="lt-todo-band-row">
                    <div class="lt-todo-status" role="group" aria-label="{{ __('label.todo_status') }}" data-todo-section="status">
                        @if ($isNew)<input type="hidden" name="status" value="{{ $ticket->status }}" />@endif
                        <x-tickets::chip-status :ticket-id="$isNew ? 'new' : $ticket->id" :status="$ticket->status" :labels="$statusLabels" :float="false"
                            :adapter="$isNew ? 'todo-draft' : 'ticket'" data-lt-dropdown-float="" />
                    </div>
                    @if (! $isNew)
                        @can('timesheets.create')
                            @module('timesheets', $todoProjectId)
                                @include('tickets::partials.todoWindowTimer', ['parentTicketId' => $ticket->id])
                            @endmodule
                        @endcan
                    @endif
                </div>
            </div>
        </x-slot:below>
    </x-global::actions.modal-header>

    <div class="lt-todo-body lt-detail-body">
        {!! $tpl->displayNotification() !!}

        @if ($canEdit || trim(strip_tags((string) $ticket->description, '<img><iframe>')) !== '')
        <x-global::elements.card class="lt-todo-description" :title="__('label.description')">
            @if ($isNew)
                <div class="lt-editor-box"><textarea name="description" id="ticketDescription" class="tiptapComplex" data-todo-description aria-label="{{ __('label.description') }}">{!! htmlentities((string) $ticket->description) !!}</textarea>@if ($canEdit)<i class="fa fa-pencil" aria-hidden="true"></i>@endif</div>
                <input type="hidden" name="acceptanceCriteria" value="" />
            @else
                <form data-todo-text="description">
                    {{-- The editor reads the to-do's id from here for image uploads. --}}
                    <input type="hidden" name="id" value="{{ $ticket->id }}" />
                    <div class="lt-editor-box{{ $canEdit ? '' : ' lt-editor-box--read' }}"><textarea name="description" id="ticketDescription" class="tiptapComplex" data-todo-description aria-label="{{ __('label.description') }}">{!! htmlentities((string) $ticket->description) !!}</textarea>@if ($canEdit)<i class="fa fa-pencil" aria-hidden="true"></i>@endif</div>
                    @if ($canEdit)
                        <div class="lt-todo-text-actions" data-todo-text-actions hidden>
                            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.save') }}</x-global::forms.button>
                            <x-global::forms.button inputType="button" contentRole="default" data-todo-text-cancel>{{ __('links.cancel') }}</x-global::forms.button>
                        </div>
                    @endif
                </form>
            @endif
        </x-global::elements.card>
        @endif

        <div class="lt-todo-side lt-detail-side">
            @include('tickets::submodules.todoWindowDetails')
            @dispatchEvent('beforeEndRightColumn', ['ticket' => $ticket])
        </div>

        @if (! $isNew)
            <div class="lt-todo-subtasks">
                @dispatchEvent('beforeSubtasks', ['ticketId' => $ticket->id])
                <x-global::hx
                    wrapperId="ticketSubtasks"
                    :for="\Leantime\Domain\Tickets\Hxcontrollers\Subtasks::class"
                    :id="$ticket->id"
                    trigger="load"
                />
            </div>

            <x-global::elements.card class="lt-todo-discussion">
                {{-- The heading names what is shown, so it switches with it. --}}
                <x-slot:title><span data-todo-panel="comments">{{ __('tabs.discussion') }}</span><span data-todo-panel="history" hidden>{{ __('tabs.history') }}</span></x-slot:title>
                <x-slot:header>
                    <x-global::forms.button-group segmented :label="__('tabs.discussion')">
                        <x-global::forms.button inputType="button" contentRole="default" class="active" aria-pressed="true" data-todo-show="comments">{{ __('text.comments') }} <span data-comments-count>{{ (int) ($numComments ?? 0) }}</span></x-global::forms.button>
                        <x-global::forms.button inputType="button" contentRole="default" aria-pressed="false" data-todo-show="history">{{ __('tabs.history') }}</x-global::forms.button>
                    </x-global::forms.button-group>
                </x-slot:header>

                <div data-todo-panel="comments">
                    {{-- Oldest first: the newest comment sits right above the field for the next one. --}}
                    @include('comments::submodules.generalComment', ['comments' => array_reverse($comments ?: []), 'commentProjectId' => $todoProjectId])
                </div>
                <div data-todo-panel="history" hidden>
                    <x-global::hx :for="\Leantime\Domain\Tickets\Hxcontrollers\TicketHistory::class" :id="$ticket->id" trigger="lt-todo-history" loaderCount="3" data-todo-history />
                </div>
            </x-global::elements.card>

            @include('tickets::submodules.todoWindowFiles')
        @endif
    </div>

    @if ($canEdit)
        <div class="lt-todo-foot">
            <div class="lt-todo-foot-actions" data-todo-foot>
                @if ($isNew)
                    <x-global::forms.button inputType="submit" contentRole="primary" class="saveTicketBtn">{{ __('buttons.save') }}</x-global::forms.button>
                    <x-global::forms.button inputType="submit" variant="outline" data-todo-close-after>{{ __('buttons.save_and_close') }}</x-global::forms.button>
                @else
                    <x-global::forms.button inputType="button" contentRole="primary" class="saveTicketBtn" data-todo-save>{{ __('buttons.save') }}</x-global::forms.button>
                    <x-global::forms.button inputType="button" variant="outline" data-todo-save="close">{{ __('buttons.save_and_close') }}</x-global::forms.button>
                @endif
            </div>
            @if (! $isNew)
                <span class="lt-todo-made">{{ __('label.created_by') }} {{ $ticket->userFirstname }} {{ $ticket->userLastname }} · {{ __('label.last_updated') }} {{ format(! empty($ticket->modified) ? $ticket->modified : $ticket->date)->date() }}</span>
            @endif
        </div>
    @elseif (! $isNew)
        <div class="lt-todo-foot">
            <span class="lt-todo-made">{{ __('label.created_by') }} {{ $ticket->userFirstname }} {{ $ticket->userLastname }} · {{ __('label.last_updated') }} {{ format(! empty($ticket->modified) ? $ticket->modified : $ticket->date)->date() }}</span>
        </div>
    @endif

@if ($isNew)
</form>
@endif
</div>

<script type="text/javascript">
    jQuery(document).ready(function () {
        @if (isset($_GET['closeModal']))
            jQuery.nmTop().close();
            return;
        @endif

        var shown = leantime.todoWindow.init();

        @unless ($canEdit)
            leantime.authController.makeInputReadonly(shown);
            @can('comments.create', $todoProjectId)
                leantime.commentsController.enableCommenterForms();
            @endcan
        @endunless
    });
</script>
