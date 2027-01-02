@php
    $canvasTitle = '';
    $allCanvas = $allCanvas ?? [];
    $canvasIcon = $canvasIcon ?? '';
    $canvasTypes = $canvasTypes ?? [];
    $statusLabels = $statusLabels ?? [];
    $relatesLabels = $relatesLabels ?? [];
    $dataLabels = $dataLabels ?? [];
    $disclaimer = $disclaimer ?? '';
    $canvasItems = $canvasItems ?? [];

    $filter['status'] = $_GET['filter_status'] ?? (session('filter_status') ?? 'all');
    session(['filter_status' => $filter['status']]);
    $filter['relates'] = $_GET['filter_relates'] ?? (session('filter_relates') ?? 'all');
    session(['filter_relates' => $filter['relates']]);

    // get canvas title
    foreach ($allCanvas as $canvasRow) {
        if ($canvasRow['id'] == ($currentCanvas ?? '')) {
            $canvasTitle = $canvasRow['title'];
            break;
        }
    }


@endphp

<style>
    .canvas-row { margin-left: 0px; margin-right: 0px;}
    .canvas-title-only { border-radius: var(--box-radius-small); }
    h4.canvas-element-title-empty { background: white !important; border-color: white !important; }
    div.canvas-element-center-middle { text-align: center; }
</style>

<x-global::layout.page-header icon="fa {{ $canvasIcon }}">
    @if(count($allCanvas) > 0)
        <x-slot:switcher>
            <x-global::subjectSwitcher
                :parent="__('headline.' . $canvasSlug . '.board')"
                :current="$canvasTitle">
                @can('blueprints.create')
                    <li><a href="#/blueprints/{{ $canvasSlug }}/boardDialog">{!! __('links.icon.create_new_board') !!}</a></li>
                @endcan
                <li class="border"></li>
                @foreach($allCanvas as $canvasRow)
                    <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas/{{ $canvasRow['id'] }}">{{ e($canvasRow['title']) }}</a></li>
                @endforeach
            </x-global::subjectSwitcher>
        </x-slot:switcher>
    @else
        {!! __("headline.$canvasSlug.board") !!}
    @endif
    @if(count($allCanvas) > 0)
        <x-slot:actions>
            <x-global::actions.dropdown variant="header-menu">
                @can('blueprints.edit')
                    <li><a href="#/blueprints/{{ $canvasSlug }}/boardDialog/{{ $currentCanvas }}" class="editCanvasLink ">{!! __('links.icon.edit') !!}</a></li>
                @endcan
                <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/export/{{ $currentCanvas }}">{!! __('links.icon.export') !!}</a></li>
                <li><a href="javascript:window.print();">{!! __('links.icon.print') !!}</a></li>
                @can('blueprints.delete')
                    <li><a href="#/blueprints/{{ $canvasSlug }}/delCanvas/{{ $currentCanvas }}" class="delete" data-lt-permitted>{!! __('links.icon.delete') !!}</a></li>
                @endcan

            </x-global::actions.dropdown>
        </x-slot:actions>
    @endif
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::navigation.view-tabs>
        <x-slot:actions>
            @if(\Illuminate\Support\Facades\Gate::allows('blueprints.create') && count($canvasTypes) == 1 && count($allCanvas) > 0)
                <x-global::forms.button tag="a" link="#/blueprints/{{ $canvasSlug }}/editCanvasItem?type={{ $elementName }}&canvasId={{ (int) $currentCanvas }}"
                   contentRole="primary" id="{{ $elementName }}">{!! __('links.add_new_canvas_item' . $canvasSlug) !!}</x-global::forms.button>
            @endif
            @if(count($allCanvas) > 0 && ! empty($statusLabels))
                <x-global::actions.dropdown variant="filter">
                    <x-slot:trigger class="btn-link">
                        @if($filter['status'] == 'all' || ! isset($statusLabels[$filter['status']]))
                            <i class="fas fa-filter"></i> {!! __('status.all') !!} {!! __('links.view') !!}
                        @else
                            <i class="fas fa-fw {!! __($statusLabels[$filter['status']]['icon']) !!}"></i> {{ $statusLabels[$filter['status']]['title'] }} {!! __('links.view') !!}
                        @endif
                    </x-slot:trigger>
                    <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas?filter_status=all" @if($filter['status'] == 'all') class="active" @endif><i class="fas fa-globe"></i> {!! __('status.all') !!}</a></li>
                    @foreach($statusLabels as $key => $data)
                        <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas?filter_status={{ $key }}" @if($filter['status'] == $key) class="active" @endif><i class="fas fa-fw {{ $data['icon'] }}"></i> {{ $data['title'] }}</a></li>
                    @endforeach
                </x-global::actions.dropdown>
            @endif
            @if(count($allCanvas) > 0 && ! empty($relatesLabels))
                <x-global::actions.dropdown variant="filter">
                    <x-slot:trigger class="btn-link">
                        @if($filter['relates'] == 'all' || ! isset($relatesLabels[$filter['relates']]))
                            <i class="fas fa-fw fa-globe"></i> {!! __('relates.all') !!} {!! __('links.view') !!}
                        @else
                            <i class="fas fa-fw {!! __($relatesLabels[$filter['relates']]['icon']) !!}"></i> {{ $relatesLabels[$filter['relates']]['title'] }} {!! __('links.view') !!}
                        @endif
                    </x-slot:trigger>
                    <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas?filter_relates=all" @if($filter['relates'] == 'all') class="active" @endif><i class="fas fa-globe"></i> {!! __('relates.all') !!}</a></li>
                    @foreach($relatesLabels as $key => $data)
                        <li><a href="{{ BASE_URL }}/blueprints/{{ $canvasSlug }}/showCanvas?filter_relates={{ $key }}" @if($filter['relates'] == $key) class="active" @endif><i class="fas fa-fw {{ $data['icon'] }}"></i> {{ $data['title'] }}</a></li>
                    @endforeach
                </x-global::actions.dropdown>
            @endif
        </x-slot:actions>
    </x-global::navigation.view-tabs>

    {{-- The page (showCanvas) opens the content box and closes .maincontent. --}}
