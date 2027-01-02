@php
    $currentMilestone = $milestone ?? null;
    $milestones = $milestones ?? [];
    $statusLabels = $statusLabels ?? [];
@endphp

<script type="text/javascript">
    window.onload = function() {
        if (!window.jQuery) {
            //It's not a modal
            location.href="{{ BASE_URL }}/tickets/roadmap?showMilestoneModal={{ $currentMilestone->id }}";
        }
    }
</script>

@php
    $isNew = empty($currentMilestone->id);
    $canEdit = can($isNew ? 'tickets.create' : 'tickets.edit', $currentMilestone->projectId ?? null);

    // The top of the window has the milestone's own color, so it can't be mistaken for a to-do. Only a hex
    // color goes into the style; without one it is gray. The flag turns dark where white is hard to see.
    $color = '#'.ltrim(trim((string) ($currentMilestone->tags ?? '')), '#');
    $whiteContrast = \Leantime\Core\Support\ColorContrast::ratio($color, '#ffffff');
    $colorStyle = $whiteContrast === null ? null
        : '--lt-area-color: '.$color.'; --lt-area-on-color: '.($whiteContrast < 3 ? '#1a1a1a' : '#fff');
    $percentDone = (int) ($percentDone ?? 0);
    $percentLabel = sprintf(__('text.percent_complete'), $percentDone);
@endphp

{{-- The title and Save stand outside the form in the page, and belong to it by its id: the comments under the
     text have a form of their own, and forms can't be nested. --}}
<div class="lt-detail-window" data-milestone-window>
<x-global::actions.modal-header band class="lt-title-area--colored" :style="$colorStyle">
    @if ($canEdit)
        <x-slot:title><i class="fa fa-flag" aria-hidden="true"></i> {{ __('label.milestone') }}</x-slot:title>
    @else
        {{-- For people who can only read, the name is text: a box says "click to write here". --}}
        <x-slot:eyebrow><i class="fa fa-flag" aria-hidden="true"></i> {{ __('label.milestone') }}</x-slot:eyebrow>
        <x-slot:title>{{ $currentMilestone->headline }}</x-slot:title>
    @endif
    @if (! $isNew)
        @can('tickets.delete', $currentMilestone->projectId)
        <x-slot:actions>
            <li class="nav-header">{!! __('headline.milestone') !!}</li>
            <li><a href="#/tickets/delMilestone/{{ $currentMilestone->id }}" class="delete" data-lt-permitted><i class="fa fa-trash-can"></i> {{ __('links.delete') }}</a></li>
        </x-slot:actions>
        @endcan
    @endif
    @if ($canEdit || $percentDone > 0)
        <x-slot:below>
            @if ($canEdit)
                <x-global::forms.title-field name="headline" id="milestoneHeadline" form="milestoneForm" autocomplete="off"
                    :value="$currentMilestone->headline" :aria-label="__('label.milestone_title')" :placeholder="__('label.milestone_title')" />
            @endif
            {{-- As on the timeline: no bar until something is done. --}}
            @if ($percentDone > 0)
                <div class="lt-title-area-progress">
                    <x-global::feedback.progress :value="$percentDone" color="var(--lt-area-color)" :label="$percentLabel" />
                    <span aria-hidden="true">{{ $percentLabel }}</span>
                </div>
            @endif
        </x-slot:below>
    @endif
</x-global::actions.modal-header>

{!! $tpl->displayNotification() !!}

<div class="lt-detail-body">
<form class="formModal lt-detail-form" id="milestoneForm" method="post" action="{{ BASE_URL }}/tickets/editMilestone/{{ $currentMilestone->id }}">
    <x-global::elements.card>
        <x-slot:title><i class="fa fa-star" aria-hidden="true"></i> <x-global::forms.label for="milestoneOutcome">{{ __('label.outcome_impact') }}</x-global::forms.label></x-slot:title>
        <x-global::forms.textarea rows="5" width="full" name="outcomeImpact" id="milestoneOutcome" class="lt-detail-text"
            placeholder="{{ __('input.placeholders.outcome_impact') }}">{{ $currentMilestone->outcomeImpact }}</x-global::forms.textarea>
    </x-global::elements.card>

    <div class="lt-detail-side">
        <x-global::elements.card>
            <x-slot:title><i class="fa fa-leaf" aria-hidden="true"></i> {{ __('label.details') }}</x-slot:title>
            <ul class="lt-list">
                <x-global::settings.row icon="fa fa-circle-half-stroke" tone="accent" :title="__('label.todo_status')" for="status-select">
                    <x-global::forms.select enhanced :search="false" id="status-select" name="status">
            @foreach ($statusLabels as $key => $label)
                <x-global::forms.select.option :value="$key" :selected="$currentMilestone->status == $key" :color-class="$label['class'] ?? ''">{{ $label['name'] }}</x-global::forms.select.option>
            @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>
                <x-global::settings.row icon="fa fa-user" tone="accent" :title="__('label.owner')" for="milestoneOwner">
                    <x-global::forms.select enhanced name="editorId" id="milestoneOwner">
            <option value="">{!! __('dropdown.not_assigned') !!}</option>
            @foreach ($users as $userRow)
                <option value="{{ $userRow['id'] }}"
                    @if ($currentMilestone->editorId == $userRow['id']) selected='selected' @endif
                >{{ $userRow['firstname'] }} {{ $userRow['lastname'] }}</option>
            @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>
                <x-global::settings.row icon="fa fa-calendar" :title="__('label.planned_start_date')" for="milestoneEditFrom">
                    <x-global::forms.date-picker name="editFrom" id="milestoneEditFrom" range="from" rangeGroup="milestone" :value="format($currentMilestone->editFrom)->date()" />
                </x-global::settings.row>
                <x-global::settings.row icon="fa fa-calendar-check" :title="__('label.planned_end_date')" for="milestoneEditTo">
                    <x-global::forms.date-picker name="editTo" id="milestoneEditTo" range="to" rangeGroup="milestone" :value="format($currentMilestone->editTo)->date()" />
                </x-global::settings.row>
                {{-- A milestone left in a strategy or program (#4015) says how to move it out. --}}
                <x-global::settings.row icon="fa fa-folder" tone="info" :title="__('label.project')" for="milestoneProject"
                    :help="($projectHoldsTodos ?? true) ? null : __('text.move_out_of_strategy_or_program')">
                    <x-global::forms.select enhanced name="projectId" id="milestoneProject"
                        :aria-describedby="($projectHoldsTodos ?? true) ? null : 'milestoneProject-help'">
            @foreach ($allAssignedprojects as $project)
                <option value="{{ $project['id'] }}"
                    @if (!empty($currentMilestone->projectId) && $currentMilestone->projectId == $project['id'])
                        selected
                    @elseif (empty($currentMilestone->projectId) && session('currentProject') == $project['id'])
                        selected
                    @endif
                >{{ $project['name'] }}</option>
            @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>
                <x-global::settings.row icon="fa fa-link" :title="__('label.dependent_on')" for="milestoneDependency">
                    <x-global::forms.select enhanced name="dependentMilestone" id="milestoneDependency">
            <option value="">{!! __('label.no_dependency') !!}</option>
            @foreach ($milestones as $milestoneRow)
                @if ($milestoneRow->id !== $currentMilestone->id)
                    <option value="{{ $milestoneRow->id }}"
                        @if ($currentMilestone->milestoneid == $milestoneRow->id) selected='selected' @endif
                    >{{ $milestoneRow->headline }} </option>
                @endif
            @endforeach
                    </x-global::forms.select>
                </x-global::settings.row>
                <x-global::settings.row icon="fa fa-palette" tone="warning" :title="__('label.color')" for="milestoneColor">
                    <input type="text" name="tags" id="milestoneColor" autocomplete="off" value="{{ $currentMilestone->tags }}" placeholder="{{ __('input.placeholders.pick_a_color') }}" class="simpleColorPicker lt-detail-color"/>
                </x-global::settings.row>
            </ul>
        </x-global::elements.card>
    </div>
</form>

@if (! $isNew)
    {{-- For plugins: what they know about this milestone, between its fields and its comments. --}}
    <div class="lt-detail-plugins">@dispatchEvent('afterMilestoneForm', ['milestone' => $currentMilestone])</div>

    <x-global::elements.card>
        <x-slot:title><i class="fa fa-comments" aria-hidden="true"></i> {{ __('subtitles.discussion') }}</x-slot:title>
        <input type="hidden" name="comment" value="1" />
        @include('comments::submodules.generalComment', ['formUrl' => '/tickets/editMilestone/'.$currentMilestone->id, 'commentProjectId' => $currentMilestone->projectId ?? null])
    </x-global::elements.card>
@endif
</div>

@if ($canEdit)
    <div class="lt-detail-foot">
        <x-global::forms.button tag="input" inputType="submit" form="milestoneForm" contentRole="primary" :labelText="__('buttons.save')" />
    </div>
@endif
</div>

<script type="text/javascript">
    jQuery(document).ready(function(){

        @if (isset($_GET['closeModal']))
            jQuery.nmTop().close();
            return;
        @endif

        leantime.ticketsController.initSimpleColorPicker();

        // The top of the window follows the color while it is picked.
        jQuery('#milestoneColor').on('change', function () {
            var luminance = leantime.snippets.relativeLuminance(this.value);
            if (luminance !== null) {
                jQuery(this).closest('[data-milestone-window]').find('.lt-title-area--colored').css({
                    '--lt-area-color': '#' + this.value.replace('#', ''),
                    '--lt-area-on-color': 1.05 / (luminance + 0.05) < 3 ? '#1a1a1a' : '#fff'
                });
            }
        });

        @cannot(empty($currentMilestone->id) ? 'tickets.create' : 'tickets.edit', $currentMilestone->projectId ?? null)
            leantime.authController.makeInputReadonly(".nyroModalCont");
            @can('comments.create', $currentMilestone->projectId ?? null)
                leantime.commentsController.enableCommenterForms();
            @endcan
        @endcannot


    })
</script>
