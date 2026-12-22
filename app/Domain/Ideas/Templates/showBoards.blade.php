@extends($layout)

@section('content')

@php
    $allCanvas = $allCanvas ?? [];
    $canvasTitle = '';
    $canvasLabels = $canvasLabels ?? [];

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
                :parent="__('headlines.ideas')"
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
        {!! __('headlines.ideas') !!}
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
        ['url' => BASE_URL.'/ideas/showBoards'.$canvasSuffix, 'label' => __('links.wall'), 'active' => true],
        ['url' => BASE_URL.'/ideas/advancedBoards'.$canvasSuffix, 'label' => __('links.kanban'), 'active' => false],
    ]">
        @if (\Illuminate\Support\Facades\Gate::allows('ideas.create') && count($allCanvas) > 0)
            <x-slot:actions>
                <x-global::forms.button tag="a" link="#/ideas/ideaDialog?type=idea" contentRole="primary" id="customersegment"><span class="far fa-lightbulb"></span>{!! __('buttons.add_idea') !!}</x-global::forms.button>
            </x-slot:actions>
        @endif
    </x-global::navigation.view-tabs>

    <x-global::layout.content-box id="ideaBoards" style="min-height:350px;">
        {!! $tpl->displayNotification() !!}

        @if (count($allCanvas) > 0)
            <div id="ideaMason" class="sortableTicketList" style="padding-top:10px;">

                @foreach ($canvasItems as $row)
                    <x-global::elements.card compact class="ticketBox" id="item_{{ $row['id'] }}" data-value="{{ $row['id'] }}">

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

                                <h4><a href="#/ideas/ideaDialog/{{ $row['id'] }}"
                                       data="item_{{ $row['id'] }}">{{ $tpl->escape($row['description']) }}</a></h4>

                                <div class="mainIdeaContent">
                                    <div class="kanbanCardContent">

                                        <div class="kanbanContent" style="margin-bottom: 20px; max-height:none;">
                                            {!! $tpl->escapeMinimal($row['data']) !!}
                                        </div>

                                    </div>
                                </div>

                                <div class="clearfix" style="padding-bottom: 8px;"></div>

                                <x-ideas::chip-status :idea-id="$row['id']" :box="$row['box']" :labels="$canvasLabels" />


                                <x-global::elements.author-avatar class="dropRight" :user-id="$row['author']" :name="trim(($row['authorFirstname'] ?? '').' '.($row['authorLastname'] ?? ''))" />

                                <div class="pull-right" style="margin-right:10px;">

                                    <a href="#/ideas/ideaDialog/{{ $row['id'] }}"
                                       class="" data="item_{{ $row['id'] }}" aria-label="{{ __('text.comments') }}"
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

                @endforeach

            </div>
            @if (count($canvasItems) == 0)
                <div class='center'>
                    <div style='width:30%' class='svgContainer'>
                        {!! file_get_contents(ROOT . '/dist/images/svg/undraw_new_ideas_jdea.svg') !!}
                    </div>

                    <h3>{!! __('headlines.have_an_idea') !!}</h3><br />
                    {!! __('subtitles.start_collecting_ideas') !!}<br/><br/>
                </div>
            @endif
            <div class="clearfix"></div>

        @else
            <br/><br/>
            <div class='center'>
                <div style='width:30%' class='svgContainer'>
                    {!! file_get_contents(ROOT . '/dist/images/svg/undraw_new_ideas_jdea.svg') !!}
                </div>

                <h3>{!! __('headlines.have_an_idea') !!}</h3><br />
                {!! __('subtitles.start_collecting_ideas') !!}<br/><br/>
                @can('ideas.create')
                <x-global::forms.button tag="a" link="javascript:void(0)"
                   class="addCanvasLink" contentRole="primary">{!! __('links.icon.create_new_board') !!}</x-global::forms.button>
                @endcan
            </div>

        @endif
        <!-- Modals -->

        <div class="modal fade bs-example-modal-lg" id="addCanvas">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <form action="" method="post">
                        <div class="modal-header">
                            <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                            <h4 class="modal-title">{!! __('headlines.start_new_idea_board') !!}</h4>
                        </div>
                        <div class="modal-body">
                            <x-global::forms.field for="newIdeaBoardTitle" :label="__('label.topic_idea_board')">
                                <x-global::forms.text-input width="full" name="canvastitle" id="newIdeaBoardTitle" placeholder="{{ __('input.placeholders.name_for_idea_board') }}" />
                            </x-global::forms.field>
                        </div>
                        <div class="modal-footer">
                            <x-global::forms.button inputType="button" contentRole="tertiary"
                                    data-dismiss="modal">{!! __('buttons.close') !!}</x-global::forms.button>
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.create_board')" name="newCanvas"/>
                        </div>
                    </form>
                </div><!-- /.modal-content -->
            </div><!-- /.modal-dialog -->
        </div><!-- /.modal -->

        <div class="modal fade bs-example-modal-lg" id="editCanvas">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <form action="" method="post">
                        <div class="modal-header">
                            <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                            <h4 class="modal-title">{!! __('headlines.edit_board_name') !!}</h4>
                        </div>
                        <div class="modal-body">
                            <x-global::forms.field for="editIdeaBoardTitle" :label="__('label.title_idea_board')">
                                <x-global::forms.text-input width="full" name="canvastitle" id="editIdeaBoardTitle" value="{{ $canvasTitle }}" />
                            </x-global::forms.field>
                        </div>
                        <div class="modal-footer">
                            <x-global::forms.button inputType="button" contentRole="tertiary"
                                    data-dismiss="modal">{!! __('buttons.close') !!}</x-global::forms.button>
                            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="editCanvas"/>
                        </div>
                    </form>
                </div><!-- /.modal-content -->
            </div><!-- /.modal-dialog -->
        </div><!-- /.modal -->

        <div class="clearfix"></div>

    </x-global::layout.content-box>
</div>

@once
@push('scripts')
<script type="text/javascript">

    jQuery(document).ready(function () {

        leantime.ideasController.initMasonryWall();
        leantime.ideasController.initBoardControlModal();
        leantime.ideasController.initWallImageModals();

        @cannot('ideas.edit')
        leantime.authController.makeInputReadonly(".maincontentinner");
        @endcannot

        @if (isset($_GET['showIdeaModal']))
            @php
                if ($_GET['showIdeaModal'] == '') {
                    $modalUrl = '&type=idea';
                } else {
                    $modalUrl = '/' . (int) $_GET['showIdeaModal'];
                }
            @endphp

        leantime.ideasController.openModalManually("{{ BASE_URL }}/ideas/ideaDialog{{ $modalUrl }}");
        window.history.pushState({}, document.title, '{{ BASE_URL }}/ideas/showBoards{{ ! empty($currentCanvas) ? '/'.(int) $currentCanvas : '' }}');

        @endif
    });

</script>
@endpush
@endonce

@endsection
