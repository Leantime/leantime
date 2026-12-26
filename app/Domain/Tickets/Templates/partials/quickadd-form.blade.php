@php
/**
 * The "add a to-do" form at the top of a kanban column (an actions.add-panel), and on a grouped
 * board the "+" that opens it (an actions.add-toggle). On an ungrouped board the "+" sits in the
 * column's header instead (showKanban), so this renders the form only.
 *
 * @var int|string  $statusId     Status column ID
 * @var string|null $swimlaneKey  Swimlane identifier
 * @var bool        $withToggle   Render the "+" above the form (grouped boards)
 * @var array|null  $reopenState  Session flash data: re-show the form after a failed or "add another" save
 * @var int|null    $kanbanViewProjectId  The board's project (from ShowKanban); the session's project when unset
 */
$panelId = 'quickadd-'.$statusId.'-'.($swimlaneKey ?? 'default');
$isActive = !empty($reopenState)
    && $reopenState['status'] == $statusId
    && ($reopenState['swimlane'] ?? null) == ($swimlaneKey ?? null);

$savedHeadline = $isActive ? ($reopenState['headline'] ?? '') : '';
$hasError = $isActive && !empty($reopenState['error']);
@endphp

@if ($withToggle ?? false)
    <div class="quickaddToggleRow">
        <x-global::actions.add-toggle :for="$panelId" variant="icon" reveal="hover" :expanded="$isActive" />
    </div>
@endif

<x-global::actions.add-panel :id="$panelId" :open="$isActive" class="quickaddContainer" data-status="{{ $statusId }}" data-swimlane="{{ $swimlaneKey ?? '' }}">
    <form method="post"
          class="quickAddForm"
          id="quickadd-form-{{ $statusId }}-{{ $swimlaneKey ?? 'default' }}"
          data-quickadd-form
          data-lt-save-in-place
          data-submitting="false">
        <input type="hidden" name="quickadd" value="1" />
        {{-- This board's project: another tab may switch projects before this form is sent. --}}
        <input type="hidden" name="projectId" value="{{ (int) ($kanbanViewProjectId ?? session('currentProject')) }}" />
        <input type="hidden" name="status" value="{{ $statusId }}" />
        <input type="hidden" name="swimlane" value="{{ $swimlaneKey ?? '' }}" />
        <input type="hidden" name="groupBy" value="{{ $currentGroupBy ?? '' }}" />
        <input type="hidden" name="milestone" value="{{ $searchCriteria['milestone'] ?? '' }}" />
        <input type="hidden" name="sprint" value="{{ session('currentSprint') ?? '' }}" />
        <input type="hidden" name="stay_open" value="0" data-stay-open-input />

        @if (! empty($programBoard) && ! empty($availableProjects))
            {{-- Program board: a new task must belong to exactly one child project. --}}
            <div class="form-group">
                <x-global::forms.select name="quickaddProjectId" class="form-control" required aria-label="{{ __('label.project') }}">
                    <option value="">{{ __('label.project') }}…</option>
                    @foreach ($availableProjects as $quickAddProjectId => $quickAddProjectName)
                        <option value="{{ $quickAddProjectId }}">{{ $tpl->escape($quickAddProjectName) }}</option>
                    @endforeach
                </x-global::forms.select>
            </div>
        @endif

        <div class="form-group">
            <x-global::forms.label for="headline-{{ $statusId }}-{{ $swimlaneKey ?? 'default' }}" class="sr-only">{{ __('label.taskName', 'Task name') }}</x-global::forms.label>
            <x-global::forms.text-input
                   name="headline"
                   id="headline-{{ $statusId }}-{{ $swimlaneKey ?? 'default' }}"
                   class="quickAddInput {{ $hasError ? 'error' : '' }}"
                   placeholder="{{ __('label.quickAddPlaceholder', 'What are you working on? ↵') }}"
                   value="{{ $savedHeadline }}"
                   :autofocus="(bool) $isActive"
                   data-quickadd-input
                   data-lt-add-focus />

            @if ($hasError)
                <div class="error-message" role="alert">{{ $reopenState['error'] }}</div>
            @endif

            <div id="quick-add-help-{{ $statusId }}-{{ $swimlaneKey ?? 'default' }}" class="sr-only">
                {{ __('label.quickAddHelp', 'Press Enter to save and close. Press Shift plus Enter to save and add another task. Press Escape to cancel.') }}
            </div>
        </div>

        <div class="formButtonContainer">
            <x-global::forms.button inputType="submit" contentRole="primary" onclick="this.closest('form').querySelector('[data-stay-open-input]').value = '0';">{{ __('buttons.save', 'Save') }}</x-global::forms.button>
            <x-global::forms.button inputType="button" contentRole="secondary" data-lt-add-close>
                {{ __('buttons.cancel', 'Cancel') }}
            </x-global::forms.button>
            <i class="fa fa-circle-question"
               data-tippy-content="{{ __('label.quickAddShortcuts', '<strong>Keyboard Shortcuts:</strong><br>Enter: Save and close<br>Shift+Enter: Save and add another<br>Esc: Cancel') }}"
               tabindex="0"
               aria-label="{{ __('label.keyboardShortcutsHelp', 'Keyboard shortcuts help') }}"></i>
        </div>
    </form>
</x-global::actions.add-panel>
