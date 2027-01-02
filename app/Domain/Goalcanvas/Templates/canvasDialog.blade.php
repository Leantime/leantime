@extends($layout)
@section('content')
    @php
        $hiddenRelatesLabels = $relatesLabels ?? [];

        // Saving a new item needs goals.create, an existing one goals.edit (as the services check).
        $itemSavePermission = ($id ?? '') === '' ? 'goals.create' : 'goals.edit';

        // Metric preview — from the SAVED values; re-renders on save.
        $mType  = $canvasItem['metricType'] ?: 'number';  // new goals default to # (no math)
        $mStart = (float) ($canvasItem['startValue'] ?? 0);
        $mCur   = (float) ($canvasItem['currentValue'] ?? 0);
        $mGoal  = (float) ($canvasItem['endValue'] ?? 0);
        $mPct   = ($mGoal - $mStart) != 0 ? max(0, min(100, (($mCur - $mStart) / ($mGoal - $mStart)) * 100)) : 0;
        $fmtM = function ($v) use ($mType) {
            $v = (float) $v;
            if ($mType === 'percent')  return rtrim(rtrim(number_format($v, 2), '0'), '.') . '%';
            if ($mType === 'currency') return '$' . number_format($v, $v == floor($v) ? 0 : 2);
            return rtrim(rtrim(number_format($v, 2), '0'), '.');
        };
    @endphp
    <script type="text/javascript">
        window.onload = function() {
            if (!window.jQuery) {
                location.href = "{{ BASE_URL }}/goalcanvas/showCanvas?showModal={{ $canvasItem['id'] }}";
            }
        }
    </script>

    <style>
        /* ── Goal dialog v1 — tabbed (Goal / Progress / Milestones) so only one
              zone shows at a time. Presentation only: fields keep name/id/class. ── */
        /* System design tokens, not a private palette (alignment pass
           2026-08-03): ink/lines/accent/sizes derive from the theme, so the
           dialog matches the rest of the app in BOTH themes. */
        .gvDialog{
            --gv-acc:var(--accent1);
            --gv-line:var(--main-border-color);
            --gv-line-soft:color-mix(in srgb, var(--main-border-color) 55%, transparent);
            --gv-ink:var(--primary-font-color);
            --gv-ink2:color-mix(in srgb, var(--primary-font-color) 68%, transparent);}
        .gvDialog .gv-values label{display:block;margin:0 0 6px;}
        .gv-unit{font-size:var(--font-size-s);font-weight:700;color:var(--gv-ink2);}

        .gv-row{margin-bottom:18px;}
        .gvDialog .gv-values select{width:100%;}

        /* Progress readout — deliberately QUIET (review 2026-08-03: the big
           teal number + gradient card pulled the eye away from the actual
           task). Ink-colored number, thin flat bar, no card, no gradient —
           the page's color budget belongs to the action (Save / the input). */
        .gv-metric-bar{padding:2px 2px 0;margin:4px 0 0;}
        .gv-mb-metric{font-size:var(--font-size-s);color:var(--gv-ink2);margin-bottom:7px;}
        .gv-metric-bar .gv-mb-top{display:flex;align-items:baseline;gap:6px;margin-bottom:8px;}
        .gv-mb-togo{margin-left:auto;font-size:var(--font-size-s);color:var(--gv-ink2);}
        .gv-mb-barrow{display:grid;grid-template-columns:minmax(0,1fr) 38px;gap:12px;align-items:start;}
        .gv-mb-pct{font-size:var(--font-size-s);color:var(--gv-ink2);text-align:right;font-variant-numeric:tabular-nums;align-self:start;line-height:12px;}
        /* Scored track — the RA planbar recipe: striped remaining segment,
           quarter score marks, and a position marker with a halo. */
        .gv-track--scored{position:relative;height:12px;border-radius:6px;overflow:visible;
            background:repeating-linear-gradient(135deg, var(--gv-line-soft) 0 5px, color-mix(in srgb, var(--main-border-color) 30%, transparent) 5px 10px);}
        .gv-track--scored .gv-fill{position:absolute;inset:0 auto 0 0;border-radius:6px 0 0 6px;opacity:1;}
        .gv-tick{position:absolute;top:2px;bottom:2px;width:1px;background:color-mix(in srgb, var(--gv-ink) 22%, transparent);}
        .gv-marker{position:absolute;top:-3px;bottom:-3px;width:2px;border-radius:2px;background:var(--gv-ink);box-shadow:0 0 0 1.5px var(--primary-background, #fff);transform:translateX(-1px);}
        /* Start / Now / Goal under the bar. Three equal columns so "Now" lands
           centred between its two anchors — the current value used to float
           above the bar with no visible label at all. */
        .gv-scale{display:grid;grid-template-columns:1fr auto 1fr;align-items:start;gap:12px;margin-top:7px;font-size:var(--font-size-xs);color:var(--gv-ink2);font-variant-numeric:tabular-nums;}
        .gv-scale-col{display:flex;flex-direction:column;gap:2px;min-width:0;}
        .gv-scale-col--now{align-items:center;text-align:center;}
        .gv-scale-col--goal{align-items:flex-end;text-align:right;}
        .gv-scale-lbl{font-size:var(--font-size-xs);text-transform:uppercase;letter-spacing:.4px;font-weight:600;opacity:.75;line-height:1.2;}
        .gv-scale-val{font-size:var(--font-size-s);color:var(--gv-ink);line-height:1.2;}
        /* The centre column holds the inline-edit input, which is taller than the
           plain end values — pull its label tight so the three baselines agree. */
        .gv-scale-col--now .gv-scale-lbl{margin-bottom:1px;}
        /* Centre the digits inside the field, not just the field inside the
           column: with the fixed-ch fallback width the number otherwise sits
           left while its label sits centred above it. */
        .gvDialog .gv-metric-bar .gv-scale-col--now input.gv-mb-input{text-align:center;}
        /* The input hugs its digits (no fill-in-the-blank dashes past the
           number) in browsers with field-sizing; others keep the fixed ch. */
        @supports (field-sizing: content){
            .gvDialog .gv-metric-bar input.gv-mb-input{field-sizing:content;width:auto!important;min-width:2.5ch!important;max-width:10ch!important;}
        }
        .gv-metric-bar .gv-mb-now{font-size:var(--font-size-xl);font-weight:700;letter-spacing:-.2px;color:var(--gv-ink);line-height:1;}
        .gv-metric-bar .gv-mb-of{font-size:var(--font-size-s);color:var(--gv-ink2);}
        .gv-metric-bar .gv-mb-of b{color:var(--gv-ink);font-weight:600;}
        .gv-track{height:6px;background:var(--gv-line-soft);border-radius:4px;overflow:hidden;}
        .gv-fill{height:100%;border-radius:4px;background:var(--gv-acc);opacity:.8;}
        .gv-values{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;max-width:480px;}
        .gv-values--new{grid-template-columns:repeat(4,1fr);max-width:640px;}

        /* Inline value edit — the RA pattern: the number IS the input.
           (Selector carries the element+class so the dialog's generic
           input[type=number] rule — same importance — can never outrank it.) */
        .gvDialog .gv-metric-bar input.gv-mb-input{font-size:var(--font-size-xl)!important;font-weight:700!important;color:var(--gv-ink)!important;border:none!important;border-bottom:1px dashed var(--gv-line)!important;border-radius:0!important;background:transparent!important;padding:0 2px 2px!important;width:5.5ch!important;height:auto!important;box-shadow:none!important;-moz-appearance:textfield;}
        .gv-mb-input::-webkit-outer-spin-button,.gv-mb-input::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
        .gvDialog .gv-metric-bar input.gv-mb-input:hover{border-bottom-color:var(--gv-ink2)!important;}
        .gvDialog .gv-metric-bar input.gv-mb-input:focus{border-bottom:1px solid var(--gv-acc)!important;outline:none!important;box-shadow:none!important;}

        /* Milestone bars on the Progress tab — read-only rows, quiet. */
        .gv-ms-bars-head{margin:0 0 12px;}
        .gv-ms-bars{display:flex;flex-direction:column;gap:11px;}
        .gv-msb-row{display:grid;grid-template-columns:9px minmax(0,1fr) 130px 38px;align-items:center;gap:12px;}
        .gv-msb-dot{width:9px;height:9px;border-radius:50%;}
        .gv-msb-name{font-size:var(--font-size-s);color:var(--gv-ink2);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .gv-msb-name:hover{color:var(--gv-acc)}
        .gv-msb-track{height:5px;background:var(--gv-line-soft);border-radius:4px;overflow:hidden;}
        .gv-msb-fill{height:100%;border-radius:4px;opacity:.75;}
        .gv-msb-pct{font-size:var(--font-size-s);color:var(--gv-ink2);text-align:right;font-variant-numeric:tabular-nums;}

        /* Milestones tab — MANAGEMENT list (RA line-item style). */
        .gv-ms-list{display:flex;flex-direction:column;}
        /* One merged row: dot | name | due | bar | % | unlink. The grid keeps the
           bar and percent columns aligned down the list (a flex row let them
           drift with the name length). */
        .gv-ms-item{display:grid;grid-template-columns:9px minmax(0,1fr) auto 130px 38px 32px;align-items:center;gap:10px;padding:9px 2px;border-bottom:1px solid var(--gv-line-soft);}
        .gv-ms-name{font-size:var(--base-font-size);color:var(--gv-ink);text-decoration:none;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
        .gv-ms-name:hover{color:var(--gv-acc)}
        .gv-ms-due{font-size:var(--font-size-s);color:var(--gv-ink2);white-space:nowrap;}
        /* The last row closes on the panel's own edge — a trailing rule under it
           is the "odd line above Save" and reads as a separator to nothing. */
        .gv-ms-list .gv-ms-item:last-child{border-bottom:0;}

        /* milestones panel */
        .gv-ms-head{display:flex;align-items:center;gap:10px;margin-bottom:2px;}
        .gv-ms-head .gv-ms-bars-head{margin:0;}
        /* Its own line under the heading, not inline with it. */
        .gv-ms-summary{font-size:var(--font-size-s);color:var(--gv-ink2);margin:0 0 12px;}
        .gv-ms-summary b{color:var(--gv-ink);font-weight:700;}
        .gv-ms-actions{margin-left:auto;display:flex;align-items:center;gap:4px;}


        @media (max-width:560px){
            .gv-values,.gv-values--new{grid-template-columns:1fr 1fr;}
            /* The name gets a line of its own; beside the date and the bar there is no room left for it. */
            .gv-ms-item{grid-template-columns:9px auto minmax(0,1fr) 38px 32px;}
            .gv-ms-name{grid-column:2 / -2;}
            .gv-ms-item > :last-child{grid-column:5;grid-row:1;}
            .gv-ms-due{grid-column:2;}
        }
    </style>

    <div class="gvDialog lt-detail-window">

        <x-global::actions.modal-header band>
            @can($itemSavePermission, $canvasItem['projectId'] ?? null)
                <x-slot:title><i class="fas {{ $canvasTypes[$canvasItem['box']]['icon'] }}" aria-hidden="true"></i> {{ $canvasTypes[$canvasItem['box']]['title'] }}</x-slot:title>
            @else
                {{-- For people who can only read, the name is text: a box says "click to write here". --}}
                <x-slot:eyebrow><i class="fas {{ $canvasTypes[$canvasItem['box']]['icon'] }}" aria-hidden="true"></i> {{ $canvasTypes[$canvasItem['box']]['title'] }}</x-slot:eyebrow>
                <x-slot:title>{{ $canvasItem['title'] }}</x-slot:title>
            @endcan
            @if (\Illuminate\Support\Facades\Gate::allows('goals.delete', $canvasItem['projectId'] ?? null) && $id != '')
                <x-slot:actions>
                    <li class="nav-header">{{ $canvasTypes[$canvasItem['box']]['title'] }}</li>
                    <li>
                        <a href="{{ BASE_URL }}/goalcanvas/delCanvasItem/{{ $id }}" class="formModal delete" data-lt-permitted>
                            <i class="fa fa-trash-can"></i> {{ __('links.delete') }}
                        </a>
                    </li>
                </x-slot:actions>
            @endif
            @can($itemSavePermission, $canvasItem['projectId'] ?? null)
                <x-slot:below>
                    <x-global::forms.title-field name="title" id="goalTitleInput" form="goalForm" autocomplete="off"
                        :value="$canvasItem['title']" :aria-label="__('goalcanvas.name_goal')" :placeholder="__('goalcanvas.name_goal')" />
                </x-slot:below>
            @endcan
        </x-global::actions.modal-header>

        {{-- The title and Save belong to this form by its id. The discussion has a form of its own and stays next to
             this one: nested, the browser drops the inner form and Save does nothing. --}}
        <div class="lt-detail-body">
        <form class="formModal lt-detail-form" id="goalForm" method="post" action="{{ BASE_URL . "/goalcanvas/editCanvasItem/$id" }}">

            <input type="hidden" value="{{ $currentCanvas }}" name="canvasId">
            <input type="hidden" value="{{ $canvasItem['box'] }}" name="box" id="box">
            <input type="hidden" value="{{ $id }}" name="itemId" id="itemId">
            <input type="hidden" name="changeItem" value="1">

            {{-- Drawn from stored values, so there is nothing to show before the first save. --}}
            @if ($id !== '')
                <x-global::elements.card>
                    <x-slot:title><i class="fa fa-chart-line" aria-hidden="true"></i> {{ __('goalcanvas.tab_progress') }}</x-slot:title>
                    @include('goalcanvas::partials.progressReadout')
                </x-global::elements.card>
            @endif

            {{-- What the goal measures. Set up once, so it is folded in on a saved goal. --}}
            <x-global::elements.accordion class="gv-setup" :open="$id === ''" :title="__('goalcanvas.metric_label')">
                <div id="measureGoalContainer" class="gv-row">
                    <x-global::forms.text-input width="full" name="description" id="goalDescriptionInput" value="{{ $canvasItem['description'] }}" aria-label="{{ __('goalcanvas.metric_label') }}" />
                </div>
                <div class="gv-values @if ($id === '') gv-values--new @endif">
                    <div>
                        <x-global::forms.label for="goalMetricType">{{ __('label.type') }}</x-global::forms.label>
                        <x-global::forms.select name="metricType" id="goalMetricType" enhanced :search="false">
                            <option value="number" @if ($mType == 'number') selected @endif>{{ __('goalcanvas.type_number') }}</option>
                            <option value="percent" @if ($mType == 'percent') selected @endif>{{ __('goalcanvas.type_percent') }}</option>
                            <option value="currency" @if ($mType == 'currency') selected @endif>{{ __('goalcanvas.type_currency') }}</option>
                        </x-global::forms.select>
                    </div>
                    <div>
                        <x-global::forms.label for="goalStartValue">{{ __('goalcanvas.v_start') }} <span class="gv-unit"></span></x-global::forms.label>
                        <x-global::forms.text-input width="full" type="number" step="0.01" name="startValue" id="goalStartValue" value="{{ $canvasItem['startValue'] }}" />
                    </div>
                    {{-- New goals only: a saved goal's current value is updated on the Progress tab. --}}
                    @if ($id === '')
                        <div>
                            <x-global::forms.label for="goalCurrentValue">{{ __('goalcanvas.v_now') }} <span class="gv-unit"></span></x-global::forms.label>
                            <x-global::forms.text-input width="full" type="number" step="0.01" name="currentValue" id="goalCurrentValue" value="" placeholder="0" />
                        </div>
                    @endif
                    <div>
                        <x-global::forms.label for="goalEndValue">{{ __('goalcanvas.v_goal') }} <span class="gv-unit"></span></x-global::forms.label>
                        <x-global::forms.text-input width="full" type="number" step="0.01" name="endValue" id="goalEndValue" value="{{ $canvasItem['endValue'] }}" />
                    </div>
                </div>
            </x-global::elements.accordion>

            @if ($id !== '')
                <div>
                        @include('goalcanvas::partials.milestonesSection')

                        @can('goals.edit', $canvasItem['projectId'] ?? null)
                            <div class="row" id="newMilestone" style="display:none;">
                                <div class="col-md-12">
                                    <x-global::forms.text-input width="50%" name="newMilestone" /><br />
                                    <input type="hidden" name="type" value="milestone" />
                                    <input type="hidden" name="goalcanvasitemid" value="{{ $id }}" />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryCanvasSubmitButton').click()" contentRole="primary" />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.cancel')" onclick="leantime.goalCanvasController.toggleMilestoneSelectors('hide')" contentRole="tertiary" />
                                </div>
                            </div>
                            <div class="row" id="existingMilestone" style="display:none;">
                                <div class="col-md-12">
                                    <x-global::forms.select data-placeholder="{{ __('input.placeholders.filter_by_milestone') }}" name="existingMilestone" class="user-select">
                                        <option value=""></option>
                                        @foreach ($milestones as $milestoneRow)
                                            <option value="{{ $milestoneRow->id }}">{{ $milestoneRow->headline }}</option>
                                        @endforeach
                                    </x-global::forms.select>
                                    <input type="hidden" name="type" value="milestone" />
                                    <input type="hidden" name="goalcanvasitemid" value="{{ $id }}" />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.save')" onclick="jQuery('#primaryCanvasSubmitButton').click()" contentRole="primary" />
                                    <x-global::forms.button tag="input" inputType="button" :labelText="__('buttons.cancel')" onclick="leantime.goalCanvasController.toggleMilestoneSelectors('hide')" contentRole="tertiary" />
                                </div>
                            </div>
                        @endcan
                </div>
            @endif

            <div class="lt-detail-side">
                <x-global::elements.card>
                    <x-slot:title><i class="fa fa-leaf" aria-hidden="true"></i> {{ __('goalcanvas.side_details') }}</x-slot:title>
                    <ul class="lt-list">
                        @if (!empty($statusLabels))
                            <x-global::settings.row icon="fa fa-circle-half-stroke" tone="accent" :title="__('label.status')" for="statusCanvas">
                        <x-global::forms.select width="full" name="status" id="statusCanvas" enhanced :search="false">
                            @foreach ($statusLabels as $key => $data)
                                @if ($data['active'])
                                    <x-global::forms.select.option :value="$key" :selected="$canvasItem['status'] == $key" icon="fas {{ $data['icon'] }}">{{ $data['title'] }}</x-global::forms.select.option>
                                @endif
                            @endforeach
                        </x-global::forms.select>
                            </x-global::settings.row>
                        @endif
                        <x-global::settings.row icon="fa fa-calendar" :title="__('label.start_date')" for="goalStartDate">
                            <x-global::forms.date-picker id="goalStartDate" name="startDate" range="from" rangeGroup="goal" :value="format($canvasItem['startDate'])->date()" />
                        </x-global::settings.row>
                        <x-global::settings.row icon="fa fa-calendar-check" :title="__('label.end_date')" for="goalEndDate">
                            <x-global::forms.date-picker id="goalEndDate" name="endDate" range="to" rangeGroup="goal" :value="format($canvasItem['endDate'])->date()" />
                        </x-global::settings.row>
                        @if (!empty($relatesLabels))
                            <x-global::settings.row icon="fa fa-link" :title="__('label.relates')" for="relatesCanvas">
                        <x-global::forms.select name="relates" id="relatesCanvas" enhanced :search="false">
                            @foreach ($relatesLabels as $key => $data)
                                @if ($data['active'])
                                    <x-global::forms.select.option :value="$key" :selected="$canvasItem['relates'] == $key" icon="fas {{ $data['icon'] }}">{{ $data['title'] }}</x-global::forms.select.option>
                                @endif
                            @endforeach
                        </x-global::forms.select>
                            </x-global::settings.row>
                        @endif
                    </ul>
                    @if (empty($statusLabels))
                        <input type="hidden" name="status" value="{{ $canvasItem['status'] ?? array_key_first($hiddenStatusLabels) }}" />
                    @endif
                    @if (empty($relatesLabels))
                        <input type="hidden" name="relates" value="{{ $canvasItem['relates'] ?? array_key_first($hiddenRelatesLabels) }}">
                    @endif
                </x-global::elements.card>
                <div class="lt-detail-plugins">@dispatchEvent('beforeMeasureGoalContainer', $canvasItem)</div>
            </div>
        </form>

        @if ($id !== '')
            <x-global::elements.card class="gv-discussion">
                <x-slot:title><i class="fa-solid fa-comments" aria-hidden="true"></i> {{ __('subtitles.discussion') }}</x-slot:title>
                @include('comments::submodules.generalComment', ['formUrl' => '/goalcanvas/editCanvasItem/' . $id, 'commentProjectId' => $canvasItem['projectId'] ?? null])
            </x-global::elements.card>
        @endif
        </div>

        @can($itemSavePermission, $canvasItem['projectId'] ?? null)
            <div class="lt-detail-foot">
                <x-global::forms.button tag="input" inputType="submit" form="goalForm" contentRole="primary" :labelText="__('buttons.save')" id="primaryCanvasSubmitButton" />
                <x-global::forms.button inputType="submit" form="goalForm" contentRole="secondary" id="saveAndClose" value="closeModal"
                    onclick="leantime.goalCanvasController.setCloseModal();">{{ __('buttons.save_and_close') }}</x-global::forms.button>
            </div>
        @endcan

    </div>

    <script type="text/javascript">
        jQuery(document).ready(function() {

            // Live unit cue on Start/Now/Goal so it's clear they're numbers.
            (function () {
                var typeSel = document.querySelector('.gvDialog select[name="metricType"]');
                if (typeSel) {
                    var units = { number: '#', percent: '%', currency: '$' };
                    var apply = function () {
                        var u = units[typeSel.value] || '#';
                        document.querySelectorAll('.gvDialog .gv-unit').forEach(function (s) { s.textContent = '(' + u + ')'; });
                    };
                    apply();
                    typeSel.addEventListener('change', apply);
                }
            })();

            // A new goal starts at its Start value unless Now is filled in.
            jQuery('.gvDialog #goalStartValue').on('input', function () {
                jQuery('.gvDialog #goalCurrentValue').attr('placeholder', this.value || '0');
            });

            if (window.leantime && window.leantime.tiptapController) {
                leantime.tiptapController.initSimpleEditor();
            }

            @cannot($itemSavePermission, $canvasItem['projectId'] ?? null)
            leantime.authController.makeInputReadonly(".nyroModalCont");
            @endcannot

            @cannot($itemSavePermission, $canvasItem['projectId'] ?? null) @can('comments.create', $canvasItem['projectId'] ?? null)
            leantime.commentsController.enableCommenterForms();
            @endcan @endcannot

        });
    </script>
@endsection
