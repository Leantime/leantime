@php
    use Leantime\Core\Controller\Frontcontroller;

    $currentRoute = Frontcontroller::getCurrentRoute();

    // Program boards inject their own kanban/table/list URLs + the route fragments used to
    // highlight the active tab. Per-project views fall back to the core /tickets/* routes.
    $boardTabs = $boardTabs ?? [
        'kanban' => ['url' => BASE_URL . '/tickets/showKanban', 'active' => 'Kanban'],
        'table'  => ['url' => BASE_URL . '/tickets/showAll',    'active' => 'showAll'],
        'list'   => ['url' => BASE_URL . '/tickets/showList',   'active' => 'showList'],
    ];

    $tabs = [];
    foreach (['kanban' => 'links.kanban', 'table' => 'links.table', 'list' => 'links.list'] as $key => $langKey) {
        $tabs[] = [
            'url' => $boardTabs[$key]['url'] . $searchParams,
            'label' => __($langKey),
            'active' => str_contains($currentRoute, $boardTabs[$key]['active']),
            // Too many columns for a phone: phones use the List (showAll sends them there too).
            'hideOnPhone' => $key === 'table',
        ];
    }
@endphp

{{-- Board actions (New / Filter / Group By / Cards) sit on the right of the view bar, so the board
     needs no separate toolbar row. Guarded on $searchCriteria so the partial stays safe if the nav is
     ever reused without the board context. --}}
{{-- Named "To-Dos", not from the tab labels: the Table tab is hidden on phones. --}}
<x-global::navigation.view-tabs :tabs="$tabs" :label="__('headlines.todos')">
    @isset($searchCriteria)
        <x-slot:actions>
            @dispatchEvent('filters.afterLefthandSectionOpen')
            @include('tickets::submodules.ticketNewBtn')
            @include('tickets::submodules.ticketFilter')
            @dispatchEvent('filters.beforeLefthandSectionClose')
            @if ($tableButtons ?? false)
                {{-- The table is this page's content, so its Export / Columns live in the bar too
                     (DataTables appends Columns to #tableButtons). --}}
                @dispatchEvent('filters.afterRighthandSectionOpen')
                @include('tickets::submodules.exportMenu')
                <div id="tableButtons" class="tableButtons"></div>
                @dispatchEvent('filters.beforeRighthandSectionClose')
            @endif
        </x-slot:actions>
    @endisset
</x-global::navigation.view-tabs>
