@extends($layout)

@section('content')

@php
    $currentArticle = $article ?? null;

    $wikiHL = $wikiHeadlines ?? [];
    $wikiHeadlines = [];

    function createTree($id, $parentId, &$wikiHeadlines, &$wikiHL, $indent)
    {
        $articles = array_filter($wikiHL, function ($v) use ($parentId) {
            return $v->parent == $parentId;
        });
        if (count($articles) > 0) {
            usort($articles, function ($a1, $a2) {
                return $a1->title > $a2->title;
            });
            if ($parentId != null) {
                $indent = $indent . '-';
            }
            foreach ($articles as $article) {
                if ($article->id != $id) {
                    $art = $article;
                    $art->title = $indent . $article->title;
                    $wikiHeadlines[] = $art;
                    createTree($id, $article->id, $wikiHeadlines, $wikiHL, $indent);
                }
            }
        }
    }

    if (!isset($_GET['closeModal'])) {
        echo $tpl->displayNotification();
    }

    $id = '';
    if (isset($currentArticle->id)) {
        $id = $currentArticle->id;
    }

    // Populates the options tree
    createTree($id, null, $wikiHeadlines, $wikiHL, '');
@endphp

<x-global::actions.modal-header icon="fa fa-file-lines" :title="__('headline.doc')">
    @if (isset($currentArticle->id) && $currentArticle->id != '' && \Illuminate\Support\Facades\Gate::allows('wiki.delete', $currentArticle->projectId ?? null))
        <x-slot:actions>
            <li><a href="#/wiki/delArticle/{{ $currentArticle->id }}" class="delete" data-lt-permitted><i class="fa fa-trash-can"></i> {!! __('links.delete_article') !!}</a></li>
        </x-slot:actions>
    @endif
</x-global::actions.modal-header>

<form class="formModal" method="post" action="{{ CURRENT_URL }}">

    <div class="row">
        <div class="col-md-2">
            <div class="row-fluid marginBottom">
                <x-global::elements.section-header icon="fa fa-folder">{!! __('subtitles.organization') !!}</x-global::elements.section-header>
                <x-global::forms.field for="articleParent" :label="__('label.parent')">
                    <x-global::forms.select width="full" name="parent" id="articleParent">
                        <option value="0">{{ __('label.none') }}</option>
                        @foreach ($wikiHeadlines as $parent)
                            @if ($id != $parent->id)
                                <option value="{{ $parent->id }}"
                                        {{ ($parent->id == $currentArticle->parent) ? "selected='selected'" : '' }} >{{ $tpl->escape($parent->title) }}</option>
                            @endif
                        @endforeach
                    </x-global::forms.select>
                </x-global::forms.field>

                <x-global::forms.field for="articleStatus" :label="__('label.status')">
                    <x-global::forms.select width="full" name="status" id="articleStatus">
                        <option value="draft" {{ $currentArticle->status == 'draft' ? "selected='selected'" : '' }}>{!! __('label.draft') !!}</option>
                        <option value="published" {{ $currentArticle->status == 'published' ? "selected='selected'" : '' }}>{!! __('label.published') !!}</option>
                    </x-global::forms.select>
                </x-global::forms.field>
            </div>

            @if ($id !== '')
                <x-global::elements.section-header icon="fa fa-link">{!! __('headlines.linked_milestone') !!} <x-global::elements.info-tip :text="__('tooltip.link_milestones_tooltip')" /></x-global::elements.section-header>

                <ul class="sortableTicketList" style="width:99%">
                    @if ($currentArticle->milestoneId == '')
                        <li class="ui-state-default center" id="milestone_0">
                            <h4>{!! __('headlines.no_milestone_link') !!}</h4>
                            {!! __('text.use_milestone_to_track_leancanvas') !!}<br />
                            <div class="row" id="milestoneSelectors">
                                @can('wiki.edit')
                                    <div class="col-md-12">
                                        @can('tickets.create')
                                            <a href="javascript:void(0);" onclick="leantime.leanCanvasController.toggleMilestoneSelectors('new');">{!! __('links.create_link_milestone') !!}</a> |
                                        @endcan
                                        <a href="javascript:void(0);" onclick="leantime.leanCanvasController.toggleMilestoneSelectors('existing');">{!! __('links.link_existing_milestone') !!}</a>
                                    </div>
                                @endcan
                            </div>
                            <div class="row" id="newMilestone" style="display:none;">
                                <div class="col-md-12">
                                    <x-global::forms.textarea name="newMilestone"></x-global::forms.textarea><br />
                                    <input type="hidden" name="type" value="milestone" />
                                    <input type="hidden" name="leancanvasitemid" value="{{ $id }} " />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryArticleSubmitButton').click()" contentRole="primary" />
                                    <x-global::forms.button tag="a" link="javascript:void(0);" onclick="leantime.leanCanvasController.toggleMilestoneSelectors('hide');" contentRole="tertiary">
                                        <i class="fas fa-times"></i> {!! __('links.cancel') !!}
                                    </x-global::forms.button>
                                </div>
                            </div>

                            <div class="row" id="existingMilestone" style="display:none;">
                                <div class="col-md-12">
                                    <x-global::forms.select data-placeholder="{{ __('input.placeholders.filter_by_milestone') }}" name="existingMilestone" class="user-select">
                                        <option value="">{!! __('label.all_milestones') !!}</option>
                                        @foreach ($milestones as $milestoneRow)
                                            <option value="{{ $milestoneRow->id }}"
                                                @if (isset($searchCriteria['milestone']) && ($searchCriteria['milestone'] == $milestoneRow->id))
                                                    selected='selected'
                                                @endif
                                            >{{ $milestoneRow->headline }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                    <input type="hidden" name="type" value="milestone" />
                                    <input type="hidden" name="articleId" value="{{ $id }} " />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryArticleSubmitButton').click()" contentRole="primary" />
                                    <x-global::forms.button tag="a" link="javascript:void(0);" onclick="leantime.leanCanvasController.toggleMilestoneSelectors('hide');" contentRole="tertiary">
                                        <i class="fas fa-times"></i> {!! __('links.cancel') !!}
                                    </x-global::forms.button>
                                </div>
                            </div>

                        </li>
                    @else
                        <li class="ui-state-default" id="milestone_{{ $currentArticle->milestoneId }}" class="leanCanvasMilestone" >

                            <div hx-trigger="load"
                                 hx-indicator=".htmx-indicator"
                                 hx-get="{{ BASE_URL }}/hx/tickets/milestones/showCard?milestoneId={{ $currentArticle->milestoneId }}">
                                <div class="htmx-indicator">
                                    {!! __('label.loading_milestone') !!}
                                </div>
                            </div>
                            <x-global::forms.button tag="a" link="javascript:void(0);" data-post-field="removeMilestone" data-post-value="{{ $currentArticle->milestoneId }}" class="" state="danger" variant="outline"><i class="fa fa-close"></i> {!! __('links.remove') !!}</x-global::forms.button>

                        </li>
                    @endif

                </ul>

            @endif

            <br />

        </div>
        <div class="col-md-8">

            <div class="btn-group inlineDropDownContainerLeft">
                <button data-selected="graduation-cap" type="button"
                        class="icp icp-dd btn btn-default dropdown-toggle iconpicker-container titleIconPicker"
                        data-toggle="dropdown" aria-label="{{ __('label.choose_icon') }}">
                    <span class="iconPlaceholder">
                        <i class="fa fa-file"></i>
                    </span>
                    <span class="caret"></span>
                </button>
                <div class="dropdown-menu"></div>
            </div>
            <input type="hidden" class="articleIcon" value="{{ $currentArticle->data }}" name="articleIcon"/>

            <x-global::forms.text-input variant="headline" name="title" value="{{ $tpl->escape($currentArticle->title) }}" placeholder="{{ __('input.placeholders.wiki_title') }}" style="width:80%" />

            <br />
            <x-global::forms.tags :value="$currentArticle->tags" />

            <textarea class="tiptapComplex" rows="20" cols="80" id="wikiArticleContentEditor" name="description">{{ $currentArticle->description ?? '' }}</textarea>

                <div class="row">
                    <div class="col-md-10 padding-top-sm">
                        <br />
                        <input type="hidden" name="saveTicket" value="1" />
                        <input type="hidden" id="saveAndCloseButton" name="saveAndCloseArticle" value="0" />
                        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="saveArticle" id="primaryArticleSubmitButton" />
                        <x-global::forms.button tag="input" inputType="submit" contentRole="secondary" name="saveAndCloseArticle" onclick="jQuery('#saveAndCloseButton').val('1');" :labelText="__('buttons.save_and_close')" />
                    </div>
                    <div class="col-md-2 align-right padding-top-sm">
                    </div>
                </div>

        </div>
        <div class="col-md-2"></div>
    </div>

</form>

@once
@push('scripts')
<script>

    jQuery(document).ready(function(){

        @if (isset($_GET['closeModal']))
            // Saved: the window closes, so there is nothing to set up.
            jQuery.nmTop().close();
            return;
        @endif

        // Initialize Tiptap complex editor
        if (window.leantime && window.leantime.tiptapController) {
            leantime.tiptapController.initComplexEditor();
        }

        // Only this window's icon: the doc page behind it has its own picker.
        var iconPicker = jQuery('.nyroModalCont .iconpicker-container');

        iconPicker.iconpicker({
            component:'.btn > .iconPlaceholder',
            input:'.articleIcon',
            inputSearch: true,
            defaultValue:"far fa-file-alt",
            selected: "{{ $currentArticle->data }}",
            showFooter: false,
            searchInFooter: false,
            icons: [
                {title: "far fa-file-alt", searchTerms:['icons']},
                {title: "fab fa-accessible-icon", searchTerms:['icons']},
                {title: "far fa-address-book", searchTerms:['icons']},
                {title: "fas fa-archive", searchTerms:['icons']},
                {title: "fas fa-asterisk", searchTerms:['icons']},
                {title: "fas fa-balance-scale", searchTerms:['icons']},
                {title: "fas fa-ban", searchTerms:['icons']},
                {title: "fas fa-bell", searchTerms:['icons']},
                {title: "fas fa-binoculars", searchTerms:['icons']},
                {title: "fas fa-birthday-cake", searchTerms:['icons']},
                {title: "fas fa-bolt", searchTerms:['icons']},
                {title: "fas fa-book", searchTerms:['icons']},
                {title: "fas fa-bookmark", searchTerms:['icons']},
                {title: "fas fa-briefcase", searchTerms:['icons']},
                {title: "fas fa-bug", searchTerms:['icons']},
                {title: "far fa-building", searchTerms:['icons']},
                {title: "fas fa-bullhorn", searchTerms:['icons']},
                {title: "far fa-calendar-alt", searchTerms:['icons']},
                {title: "fas fa-chart-bar", searchTerms:['icons']},
                {title: "fas fa-check-circle", searchTerms:['icons']},
                {title: "fas fa-chart-line", searchTerms:['icons']},
                {title: "fas fa-chess", searchTerms:['icons']},
                {title: "fas fa-cogs", searchTerms:['icons']},
                {title: "fas fa-comments", searchTerms:['icons']},
                {title: "fas fa-compass", searchTerms:['icons']},
                {title: "fas fa-database", searchTerms:['icons']},
                {title: "fas fa-envelope", searchTerms:['icons']},
                {title: "fas fa-exclamation-triangle", searchTerms:['icons']},
                {title: "fas fa-flask", searchTerms:['icons']},
                {title: "fas fa-globe", searchTerms:['icons']},
                {title: "fas fa-gem", searchTerms:['icons']},
                {title: "fas fa-graduation-cap", searchTerms:['icons']},
                {title: "fas fa-hand-spock", searchTerms:['icons']},
                {title: "fas fa-heart", searchTerms:['icons']},
                {title: "fas fa-home", searchTerms:['icons']},
                {title: "fas fa-image", searchTerms:['icons']},
                {title: "fas fa-info-circle", searchTerms:['icons']},
                {title: "fas fa-key", searchTerms:['icons']},
                {title: "fas fa-leaf", searchTerms:['icons']},
                {title: "fas fa-life-ring", searchTerms:['icons']},
                {title: "fas fa-lightbulb", searchTerms:['icons']},
                {title: "fas fa-link", searchTerms:['icons']},
                {title: "fas fa-location-arrow", searchTerms:['icons']},
                {title: "fas fa-lock", searchTerms:['icons']},
                {title: "fas fa-map", searchTerms:['icons']},
                {title: "fas fa-map-signs", searchTerms:['icons']},
                {title: "fas fa-money-bill-alt", searchTerms:['icons']},
                {title: "fas fa-paper-plane", searchTerms:['icons']},
                {title: "fas fa-paperclip", searchTerms:['icons']},
                {title: "fas fa-question-circle", searchTerms:['icons']},
                {title: "fas fa-quote-left", searchTerms:['icons']},
                {title: "fas fa-road", searchTerms:['icons']},
                {title: "fas fa-rocket", searchTerms:['icons']},
                {title: "fas fa-shopping-cart", searchTerms:['icons']},
                {title: "fas fa-sitemap", searchTerms:['icons']},
                {title: "fas fa-sliders-h", searchTerms:['icons']},
                {title: "fas fa-star", searchTerms:['icons']},
                {title: "fas fa-tachometer-alt", searchTerms:['icons']},
                {title: "fas fa-thermometer-half", searchTerms:['icons']},
                {title: "fas fa-thumbs-down", searchTerms:['icons']},
                {title: "fas fa-thumbs-up", searchTerms:['icons']},
                {title: "fas fa-trash-alt", searchTerms:['icons']},
                {title: "fas fa-trophy", searchTerms:['icons']},
                {title: "fas fa-user-circle", searchTerms:['icons']},
                {title: "fas fa-utensils", searchTerms:['icons']}
            ]

        });
        iconPicker.on('iconpickerSelected', function(event){
           jQuery(".articleIcon").val(event.iconpickerValue);
        });


    });

</script>
@endpush
@endonce

@endsection
