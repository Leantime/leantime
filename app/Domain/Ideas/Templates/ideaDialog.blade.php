@extends($layout)

@section('content')

@php
    $canvasItem = $canvasItem ?? [];
    $canvasTypes = $canvasTypes ?? [];

    $id = '';
    if (isset($canvasItem['id']) && $canvasItem['id'] != '') {
        $id = $canvasItem['id'];
    }
@endphp

<x-global::actions.modal-header icon="fa fa-lightbulb" :title="__('headline.idea')">
    @if ($id != '')
    @can('ideas.delete', $canvasItem['projectId'] ?? null)
        <x-slot:actions>
            <li><a href="#/ideas/delCanvasItem/{{ $id }}" class="delete" data-lt-permitted><i class="fa fa-trash-can"></i> {!! __('links.delete') !!}</a></li>
        </x-slot:actions>
    @endcan
    @endif
</x-global::actions.modal-header>

{!! $tpl->displayNotification() !!}

<form class="formModal" method="post" action="{{ BASE_URL }}/ideas/ideaDialog/{{ $id }}" id="ideaItemForm">

<div class="row">

    <div class="col-md-8">

        {{-- An existing idea stays on its own board; only new ideas go to the open board. --}}
        <input type="hidden" value="{{ $id !== '' && ! empty($canvasItem['canvasId']) ? $canvasItem['canvasId'] : $currentCanvas }}" name="canvasId"/>
        <input type="hidden" value="{{ $tpl->escape($canvasItem['box']) }}" name="box" id="box"/>
        <input type="hidden" value="{{ $id }}" name="itemId" id="itemId"/>
        <input type="hidden" name="status" value="{{ $canvasItem['status'] }}" />
        <input type="hidden" value="{{ $id }}" name="id" autocomplete="off" readonly/>

        <input type="hidden" name="milestoneId" value="{{ $canvasItem['milestoneId'] }}"/>
        <input type="hidden" name="changeItem" value="1"/>

        <x-global::forms.text-input width="full" name="description" variant="headline" value="{{ $tpl->escape($canvasItem['description']) }}"
               placeholder="{{ __('input.placeholders.short_name') }}" /><br/>

        <x-global::forms.tags :value="$canvasItem['tags']" />

        <textarea rows="3" cols="10" name="data" class="tiptapComplex"
                  placeholder="">{!! $tpl->escapeMinimal($canvasItem['data']) !!}</textarea><br/>

        @can($id === '' ? 'ideas.create' : 'ideas.edit', $canvasItem['projectId'] ?? null)
            <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" id="primaryCanvasSubmitButton" />
            <x-global::forms.button contentRole="secondary" inputType="submit" value="closeModal" id="saveAndClose">{!! __('buttons.save_and_close') !!}</x-global::forms.button>
        @endcan

        @if ($id !== '')
            <br/>
            <hr>

            <x-global::elements.section-header icon="fa fa-comments">{!! __('subtitles.discussion') !!}</x-global::elements.section-header>
            {{-- These comments sit inside the idea form; their own form is printed after it,
                 so posting a comment doesn't post the idea, and saving the idea doesn't post a comment. --}}
            @include('comments::submodules.generalComment', ['formUrl' => BASE_URL . '/ideas/ideaDialog/' . $id, 'commentProjectId' => $canvasItem['projectId'] ?? null, 'insideItemForm' => true])
        @endif

    </div>

    <div class="col-md-4">
        @if ($id !== '')
            <br/><br/>
            <x-global::elements.section-header icon="fa fa-link">{!! __('headlines.linked_milestone') !!} <x-global::elements.info-tip :text="__('tooltip.link_milestones_tooltip')" /></x-global::elements.section-header>

            <ul class="sortableTicketList" style="width:99%">
                @if ($canvasItem['milestoneId'] == '')
                    <li class="ui-state-default center" id="milestone_0">
                        <h4>{!! __('headlines.no_milestone_link') !!}</h4>
                        {!! __('text.use_milestone_to_track_idea') !!}<br/>
                        <div class="row" id="milestoneSelectors">
                            @can('ideas.edit', $canvasItem['projectId'] ?? null)
                                <div class="col-md-12">
                                    @can('tickets.create', $canvasItem['projectId'] ?? null)
                                        <a href="javascript:void(0);"
                                           onclick="leantime.ideasController.toggleMilestoneSelectors('new');">{!! __('links.create_link_milestone') !!}</a>
                                        |
                                    @endcan
                                    <a href="javascript:void(0);"
                                       onclick="leantime.ideasController.toggleMilestoneSelectors('existing');">{!! __('links.link_existing_milestone') !!}</a>
                                </div>
                            @endcan
                        </div>
                        <div class="row" id="newMilestone" style="display:none;">
                            <div class="col-md-12">
                                <x-global::forms.textarea name="newMilestone"></x-global::forms.textarea><br/>
                                <input type="hidden" name="type" value="milestone"/>
                                <input type="hidden" name="leancanvasitemid" value="{{ $id }} "/>
                                <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryCanvasSubmitButton').click()"
                                       contentRole="primary"/>
                                <a href="javascript:void(0);"
                                   onclick="leantime.ideasController.toggleMilestoneSelectors('hide');">
                                    <i class="fas fa-times"></i> {!! __('links.cancel') !!}
                                </a>
                            </div>
                        </div>

                        <div class="row" id="existingMilestone" style="display:none;">
                            <div class="col-md-12">
                                <x-global::forms.select data-placeholder="{{ __('input.placeholders.filter_by_milestone') }}"
                                        name="existingMilestone" class="user-select">
                                    <option value="">{!! __('text.all_milestones') !!}</option>
                                    @foreach ($milestones as $milestoneRow)
                                        <option value="{{ $milestoneRow->id }}"
                                            @if (isset($searchCriteria['milestone']) && ($searchCriteria['milestone'] == $milestoneRow->id))
                                                selected='selected'
                                            @endif
                                        >{{ $tpl->escape($milestoneRow->headline) }}</option>
                                    @endforeach
                                </x-global::forms.select>
                                <input type="hidden" name="type" value="milestone"/>
                                <input type="hidden" name="leancanvasitemid" value="{{ $id }} "/>
                                <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryCanvasSubmitButton').click()"
                                       contentRole="primary"/>
                                <a href="javascript:void(0);"
                                   onclick="leantime.ideasController.toggleMilestoneSelectors('hide');">
                                    <i class="fas fa-times"></i> {!! __('links.cancel') !!}
                                </a>
                            </div>
                        </div>
                    </li>
                @else
                    <li class="ui-state-default" id="milestone_{{ $canvasItem['milestoneId'] }}"
                        class="leanCanvasMilestone">

                        <div hx-trigger="load"
                             hx-indicator=".htmx-indicator"
                             hx-get="{{ BASE_URL }}/hx/tickets/milestones/showCard?milestoneId={{ $canvasItem['milestoneId'] }}">
                            <div class="htmx-indicator">
                                {!! __('label.loading_milestone') !!}
                            </div>
                        </div>
                        {{-- Posts the idea form by id. --}}
                        <a href="javascript:void(0);" data-post-form="ideaItemForm" data-post-field="removeMilestone" data-post-value="{{ $canvasItem['milestoneId'] }}" class="delete"><i class="fa fa-close"></i> {!! __('links.remove') !!}</a>

                    </li>
                @endif

            </ul>

        @endif
    </div>

</div>

</form>

@if ($id !== '')
    @include('comments::submodules.commentForm')
@endif

<div class="showDialogOnLoad" >
</div>

@once
@push('scripts')
<script type="text/javascript">
    window.onload = function () {
        if (!window.jQuery) {
            //It's not a modal
            location.href = "{{ BASE_URL }}/ideas/showBoards?showIdeaModal={{ $canvasItem['id'] }}";
        }
    }

    jQuery(document).ready(function(){

        if (window.leantime && window.leantime.tiptapController) {
            leantime.tiptapController.initComplexEditor();
        }

        @cannot($id === '' ? 'ideas.create' : 'ideas.edit', $canvasItem['projectId'] ?? null)
            leantime.authController.makeInputReadonly(".nyroModalCont");
            @can('comments.create', $canvasItem['projectId'] ?? null)
                leantime.commentsController.enableCommenterForms();
            @endcan
        @endcannot

    })
</script>
@endpush
@endonce

@endsection
