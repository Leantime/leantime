<x-global::elements.board-column-header :icon="isset($canvasTypes[$elementName]['icon']) ? 'fas '.$canvasTypes[$elementName]['icon'] : null">
    {{-- Box titles are translations that carry entities ("Products &amp; Service"): decode, then escape. --}}
    {{ html_entity_decode($canvasTypes[$elementName]['title'], ENT_QUOTES | ENT_HTML5) }}
</x-global::elements.board-column-header>
<div class="contentInner even status_{{ $elementName }}"
     {!! isset($canvasTypes[$elementName]['color']) ? 'style="background: ' . $canvasTypes[$elementName]['color'] . ';"' : '' !!}>

    @foreach($canvasItems as $row)
        @php
            $filterStatus = $filter['status'] ?? 'all';
            $filterRelates = $filter['relates'] ?? 'all';
        @endphp

        @if($row['box'] === $elementName && ($filterStatus == 'all' || $filterStatus == $row['status']) && ($filterRelates == 'all' || $filterRelates == $row['relates']))
            @php
                // Use the module-scoped count already computed by getCanvasItemsById
                // (avoids an unscoped per-item query that miscounts across modules).
                $nbcomments = (int) ($row['commentCount'] ?? 0);
            @endphp

            <x-global::elements.card compact class="ticketBox" id="item_{{ $row['id'] }}">
                <div class="row">
                    <div class="col-md-12">
                        @canany(['blueprints.edit', 'blueprints.delete'])
                            <x-global::actions.dropdown style="float:right;">
                                <li class="nav-header">{!! __('subtitles.edit') !!}</li>
                                @can('blueprints.edit')
                                    <li><a href="#/blueprints/{{ $canvasSlug }}/editCanvasItem/{{ $row['id'] }}"
                                           data="item_{{ $row['id'] }}"> {!! __('links.edit_canvas_item') !!}</a></li>
                                @endcan
                                @can('blueprints.delete')
                                    <li><a href="#/blueprints/{{ $canvasSlug }}/delCanvasItem/{{ $row['id'] }}"
                                           class="delete" data-lt-permitted
                                           data="item_{{ $row['id'] }}"> {!! __('links.delete_canvas_item') !!}</a></li>
                                @endcan

                            </x-global::actions.dropdown>
                        @endcanany

                        <h4><a href="#/blueprints/{{ $canvasSlug }}/editCanvasItem/{{ $row['id'] }}"
                               data="item_{{ $row['id'] }}">{{ $row['description'] }}</a></h4>

                        @if($row['conclusion'] != '')
                            <small>{!! $tpl->escapeMinimal($row['conclusion']) !!}</small>
                        @endif

                        <div class="clearfix" style="padding-bottom: 8px;"></div>

                        @if(! empty($statusLabels))
                            <x-blueprints::chip-label type="status" adapter="canvas" :canvas-type="$canvasType" :item-id="$row['id']" :value="$row['status'] ?? null" :labels="$statusLabels" />
                        @endif

                        @if(! empty($relatesLabels))
                            <x-blueprints::chip-label type="relates" adapter="canvas" :canvas-type="$canvasType" :item-id="$row['id']" :value="$row['relates'] ?? null" :labels="$relatesLabels" />
                        @endif

                        <x-global::elements.author-avatar class="dropRight" :user-id="$row['author']" :name="trim(($row['authorFirstname'] ?? '').' '.($row['authorLastname'] ?? ''))" />
                        <div class="pull-right" style="margin-right:10px;">
                            <span class="fas fa-comments"></span> <small>{{ $nbcomments }}</small>
                        </div>
                    </div>
                </div>

                @if($row['milestoneHeadline'] != '')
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
    <br />
    @can('blueprints.create')
        <a href="#/blueprints/{{ $canvasSlug }}/editCanvasItem?type={{ $elementName }}&canvasId={{ (int) $currentCanvas }}"
           class="" id="{{ $elementName }}"
           style="padding-bottom: 10px;">{!! __('links.add_new_canvas_item') !!}</a>
    @endcan
</div>
