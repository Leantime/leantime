@props([
    'tabs' => [],     // [['url' => …, 'label' => … (raw HTML: icon + text), 'active' => bool], …] — the page's views
                      //   optional 'hideOnPhone' => true: the tab is hidden below 576px (a view a phone can't show well)
                      //   (also pass a `label`: the default name lists every tab, hidden ones too)
    'label' => null,  // accessible name of the view nav; defaults to the tab labels joined by " / "
])

{{--
    navigation.view-tabs — the bar between the page header and the content box: the page's VIEWS on the
    left (Kanban / Table / List, Wall / Kanban, Week / List…) and its ACTIONS on the right (New, Filter,
    Group By, view settings, export). Mount it inside .maincontent, before .maincontentinner. A page
    without views passes no tabs and gets just the right-aligned actions; with neither (no tabs, and an
    actions slot that renders empty) nothing is output.

        <x-global::navigation.view-tabs :tabs="[
            ['url' => BASE_URL.'/ideas/showBoards', 'label' => __('links.wall'), 'active' => true],
            ['url' => BASE_URL.'/ideas/advancedBoards', 'label' => __('links.kanban'), 'active' => false],
        ]">
            <x-slot:actions>
                <x-global::forms.button tag="a" link="#/ideas/ideaDialog" contentRole="primary">…</x-global::forms.button>
                <x-global::actions.dropdown variant="filter">…</x-global::actions.dropdown>
            </x-slot:actions>
        </x-global::navigation.view-tabs>

    Filter / view-setting dropdowns in the actions get the white pill look with `trigger-class="btn-link"`
    (or class="btn-link" on their trigger slot); primary buttons stay primary. Views are links (server-side
    active), not an in-page tablist — for in-page panels use navigation.tabs.

    Narrow screens (tab-group.css): when views and actions don't fit on one row, the actions move to a
    second row and wrap there, right-aligned, so every button stays on screen. Below 768px their menus
    open under the actions block. A bar that fits stays on one row.
--}}
@php
    $navLabel = $label ?? implode(' / ', array_map(fn ($tab) => trim(strip_tags((string) $tab['label'])), $tabs));
    // An actions slot whose contents are all behind @if (e.g. editor-only buttons) renders empty;
    // without tabs or actions the bar would be an empty box that adds a gap above the content.
    $hasActions = isset($actions) && $actions->hasActualContent();
@endphp
@if (count($tabs) > 0 || $hasActions)
<div class="lt-tabs lt-tabs--floating lt-tabs--links hideOnPrint">
    @if (count($tabs) > 0)
        <nav class="lt-tabs-group" aria-label="{{ $navLabel }}">
            <ul>
                @foreach ($tabs as $tab)
                    <li @class(['active' => ! empty($tab['active']), 'lt-tabs-hide-phone' => ! empty($tab['hideOnPhone'])])>
                        <a href="{{ $tab['url'] }}"
                           @if (! empty($tab['active'])) aria-current="page" @endif
                           preload="mouseover">
                            {!! $tab['label'] !!}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>
    @endif

    @if ($hasActions)
        <div class="lt-tabs-actions">
            {{ $actions }}
        </div>
    @endif
</div>
@endif
