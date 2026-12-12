{{-- Board settings in the page header, behind the settings gear (fa-cog, the same as Calendar
     settings and the Weekly Planner's): per-user choice of which optional fields the cards show
     (#1859) and how cards are sorted within a column (#1536). These set up the board, so they're
     settings, not a view or a filter. Each click saves at once (no Save button, Gloria): the board
     reloads because cards render server-side, which also closes the panel. Lives outside the
     #ticketSearch form so it never leaks into the filter query string. --}}
@php
    $kanbanFields = $kanbanView['fields'] ?? [];
    $kanbanSort = $kanbanView['sort'] ?? \Leantime\Domain\Tickets\Services\KanbanViewSettings::DEFAULT_SORT;
    $kanbanSortOptions = array_keys(\Leantime\Domain\Tickets\Services\KanbanViewSettings::SORT_OPTIONS);
    $customSort = $kanbanSort !== \Leantime\Domain\Tickets\Services\KanbanViewSettings::DEFAULT_SORT;
    // The badge only shows that the sort isn't the default; the name says which one, so screen
    // readers hear "Board settings: Priority (highest first)" instead of "1".
    $settingsLabel = __('label.board_settings').($customSort ? ': '.__('label.kanban_sort_'.$kanbanSort) : '');
@endphp

{{-- keep-open: a click inside the menu doesn't close it before its change has saved. --}}
<x-global::actions.dropdown variant="header-menu" menu-as="div" menu-class="pull-right tw-p-3" menu-style="min-width:220px;" keep-open class="kanbanViewMenu">
    <x-slot:trigger data-tippy-content="{{ $settingsLabel }}" aria-label="{{ $settingsLabel }}">
        <span class="fa fa-cog" aria-hidden="true"></span>
        @if ($customSort)
            <span class="badge badge-primary" aria-hidden="true">1</span>
        @endif
    </x-slot:trigger>
    {{-- Quick clicks wait a moment, and a new change cancels a save still running (data-lt-autosave,
         core/snippets.js): every save sends the whole form, so the last one carries all the changes,
         and an earlier save's board refresh can't land before it and drop them. --}}
    <form hx-post="{{ BASE_URL }}/hx/tickets/kanbanView/save" hx-trigger="change delay:400ms" hx-sync="this:replace" hx-swap="none" data-lt-autosave>
        {{-- The board's own project: the session project can change in another tab. --}}
        <input type="hidden" name="projectId" value="{{ (int) ($kanbanViewProjectId ?? 0) }}" />
        <div class="tw-font-bold tw-mb-1">{{ __('label.kanban_card_fields') }}</div>
        @foreach ($kanbanFields as $fieldName => $isVisible)
            <div>
                <x-global::forms.checkbox variant="toggle" name="fields[]" :value="$fieldName" :id="'kanbanField-'.$fieldName"
                                          :checked="(bool) $isVisible">{{ __('label.kanban_field_'.$fieldName) }}</x-global::forms.checkbox>
            </div>
        @endforeach

        <div class="tw-font-bold tw-mb-1 tw-mt-2">{{ __('label.kanban_sort') }}</div>
        @foreach ($kanbanSortOptions as $sortOption)
            <span class="radio tw-block">
                <input type="radio"
                       name="sort"
                       value="{{ $sortOption }}"
                       id="kanbanSort-{{ $sortOption }}"
                       @checked($kanbanSort === $sortOption) />
                <x-global::forms.label for="kanbanSort-{{ $sortOption }}">{{ __('label.kanban_sort_'.$sortOption) }}</x-global::forms.label>
            </span>
        @endforeach
    </form>
</x-global::actions.dropdown>
