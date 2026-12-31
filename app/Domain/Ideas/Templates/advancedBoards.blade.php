@extends($layout)

@section('content')

@php
    $allCanvas = $allCanvas ?? [];
    $canvasLabels = $canvasLabels ?? [];
    $canvasTitle = '';

    // All states >0 (<1 is archive)
    $numberofColumns = count($canvasLabels);
    $size = floor((100 / $numberofColumns) * 100) / 100;

    // get canvas title
    foreach ($allCanvas as $canvasRow) {
        if ($canvasRow['id'] == ($currentCanvas ?? '')) {
            $canvasTitle = $canvasRow['title'];
            break;
        }
    }
@endphp

<x-global::layout.page-header icon="far fa-lightbulb">
    @if (count($allCanvas) > 0)
        <x-slot:switcher>
            <x-global::subjectSwitcher
                :parent="__('headlines.idea_management')"
                :current="$canvasTitle">
                @can('ideas.create')
                    <li><a href="#/ideas/boardDialog">{!! __('links.icon.create_new_board') !!}</a></li>
                @endcan
                <li class="border"></li>
                @foreach ($allCanvas as $canvasRow)
                    <li><a href='{{ BASE_URL }}/ideas/showBoards/{{ $canvasRow['id'] }}'>{{ $tpl->escape($canvasRow['title']) }}</a></li>
                @endforeach
            </x-global::subjectSwitcher>
        </x-slot:switcher>
    @else
        {!! __('headlines.idea_management') !!}
    @endif
    @if (count($allCanvas) > 0)
        <x-slot:actions>
            <x-global::actions.dropdown variant="header-menu">
                @canany(['ideas.edit', 'ideas.delete'])
                    @can('ideas.edit')
                        <li><a href="#/ideas/boardDialog/{{ $currentCanvas }}">{!! __('links.icon.edit') !!}</a></li>
                    @endcan
                    @can('ideas.delete')
                        <li><a href="{{ BASE_URL }}/ideas/delCanvas/{{ $currentCanvas }}" class="delete" data-lt-permitted>{!! __('links.icon.delete') !!}</a></li>
                    @endcan
                @endcanany

            </x-global::actions.dropdown>
        </x-slot:actions>
    @endif
</x-global::layout.page-header>

<div class="maincontent">
    @php
        $canvasSuffix = ! empty($currentCanvas) ? '/'.(int) $currentCanvas : '';
    @endphp
    <x-global::navigation.view-tabs :tabs="[
        ['url' => BASE_URL.'/ideas/showBoards'.$canvasSuffix, 'label' => __('links.wall'), 'active' => false],
        ['url' => BASE_URL.'/ideas/advancedBoards'.$canvasSuffix, 'label' => __('links.kanban'), 'active' => true],
    ]">
        @if (\Illuminate\Support\Facades\Gate::allows('ideas.create') && count($allCanvas) > 0)
            <x-slot:actions>
                <x-global::forms.button tag="a" link="#/ideas/ideaDialog?type=idea" contentRole="primary" id="customersegment"><span class="far fa-lightbulb"></span>{!! __('buttons.add_idea') !!}</x-global::forms.button>
            </x-slot:actions>
        @endif
    </x-global::navigation.view-tabs>

    <x-global::layout.content-box>
        {!! $tpl->displayNotification() !!}

        @if (count($allCanvas) > 0)
            <div id="sortableIdeaKanban" class="sortableTicketList" data-lt-board="ideas-{{ (int) ($currentCanvas ?? 0) }}">

                {{-- --board-columns: the columns have their final width before the last one has arrived (kanban.css). --}}
                <div class="row-fluid" style="--board-columns: {{ max(1, count($canvasLabels)) }}">

                    @foreach ($canvasLabels as $key => $statusRow)
                    <div class="column" style="width:{{ $size }}%;">

                        <x-global::elements.board-column-header :column="(string) $key" focusable>
                            @can('projectsettings.labels.manage')
                                <x-slot:actions>
                                    <a href="#/setting/editBoxLabel?module=idealabels&label={{ $key }}"
                                       class="editHeadline" aria-label="{{ __('label.rename_column') }}"><i class="fas fa-edit" aria-hidden="true"></i></a>
                                </x-slot:actions>
                            @endcan
                            {{ $statusRow['name'] }}
                        </x-global::elements.board-column-header>

                        <div class="contentInner status_{{ $key }}" data-lt-column="{{ $key }}">

                            @foreach ($canvasItems as $row)
                                @if ($row['box'] == $key)
                                    <x-global::elements.card compact class="ticketBox moveable" id="item_{{ $row['id'] }}">

                                        <div class="row">
                                            <div class="col-md-12">

                                                @canany(['ideas.edit', 'ideas.delete'])
                                                    <x-global::actions.dropdown style="float:right;">
                                                        <li class="nav-header">{!! __('subtitles.edit') !!}</li>
                                                        @can('ideas.edit')
                                                            <li><a href="#/ideas/ideaDialog/{{ $row['id'] }}" class="" data="item_{{ $row['id'] }}"> {!! __('links.edit_canvas_item') !!}</a></li>
                                                        @endcan
                                                        @can('ideas.delete')
                                                            <li><a href="#/ideas/delCanvasItem/{{ $row['id'] }}" class="delete" data-lt-permitted data="item_{{ $row['id'] }}"> {!! __('links.delete_canvas_item') !!}</a></li>
                                                        @endcan
                                                    </x-global::actions.dropdown>
                                                @endcanany

                                                <h4><a href="{{ BASE_URL }}/ideas/advancedBoards/#/ideas/ideaDialog/{{ $row['id'] }}" class=""
                                                       data="item_{{ $row['id'] }}">{{ $tpl->escape($row['description']) }}</a></h4>

                                                <div class="mainIdeaContent">

                                                    <div class="kanbanCardContent">

                                                        <div class="kanbanContent tw-line-clamp-3" style="margin-bottom: 20px">
                                                            {!! $tpl->escapeMinimal($row['data']) !!}
                                                        </div>

                                                    </div>
                                                </div>

                                                <div class="clearfix" style="padding-bottom: 8px;"></div>

                                                <x-global::elements.author-avatar class="dropRight" :user-id="$row['author']" :name="trim(($row['authorFirstname'] ?? '').' '.($row['authorLastname'] ?? ''))" />

                                                <div class="pull-right" style="margin-right:10px;">

                                                    <a href="#/ideas/ideaDialog/{{ $row['id'] }}"
                                                        data="item_{{ $row['id'] }}"
                                                        aria-label="{{ __('text.comments') }}"
                                                        {!! $row['commentCount'] == 0 ? 'style="color: grey;"' : '' !!}>
                                                        <span class="fas fa-comments"></span></a> <small>{{ $row['commentCount'] }}</small>

                                                        @php $ideaTags = array_filter(array_map('trim', explode(',', (string) ($row['tags'] ?? '')))); @endphp
                                                        @if (count($ideaTags) > 0)
                                                            &nbsp;
                                                            <x-global::actions.dropdown variant="panel" as="span" class="dropdown" menu-as="ul" menu-class="pull-right" :aria-label="sprintf(__(count($ideaTags) === 1 ? 'label.tag_count_one' : 'label.tag_count'), count($ideaTags))">
                                                                <x-slot:trigger><i class="fa fa-tags" aria-hidden="true"></i> <small>{{ count($ideaTags) }}</small></x-slot:trigger>
                                                                <li style="padding:10px"><x-global::elements.tag-list :tags="$ideaTags" /></li>
                                                            </x-global::actions.dropdown>
                                                        @endif

                                                </div>

                                            </div>
                                        </div>

                                        @if ($row['milestoneHeadline'] != '')
                                            <br/>
                                            <div hx-trigger="load"
                                                 hx-indicator=".htmx-indicator"
                                                 hx-get="{{ BASE_URL }}/hx/tickets/milestones/showCard?milestoneId={{ $row['milestoneId'] }}">
                                                <div class="htmx-indicator">
                                                    {!! __('label.loading_milestone') !!}
                                                </div>
                                            </div>
                                        @endif

                                    </x-global::elements.card>
                                @endif
                            @endforeach

                        </div>

                    </div>

                    @endforeach

                </div>
            </div>
            <div class="clearfix"></div>

        @else
            <br/><br/>
            <div class='center'>
                <div style='width:50%' class='svgContainer'>
                    {!! file_get_contents(ROOT . '/dist/images/svg/undraw_new_ideas_jdea.svg') !!}
                </div>

                <br/><h4>{!! __('headlines.have_an_idea') !!}</h4><br/>
                {!! __('subtitles.start_collecting_ideas') !!}<br/><br/>
                @can('ideas.create')
                <x-global::forms.button tag="a" link="#/ideas/boardDialog" contentRole="primary">{!! __('buttons.start_new_idea_board') !!}</x-global::forms.button>
                @endcan
            </div>

        @endif
    </x-global::layout.content-box>
</div>

@once
@push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function () {

        leantime.ideasController.setKanbanHeights();

        @can('ideas.edit')
        var ideaStatusList = [@foreach ($canvasLabels as $key => $statusRow)'{{ $key }}',@endforeach];
            leantime.ideasController.initIdeaKanban(ideaStatusList);
        @else
            leantime.authController.makeInputReadonly(".maincontentinner");
        @endcan

    });

</script>
@endpush
@endonce

@endsection
