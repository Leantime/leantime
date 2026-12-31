{{--
    The period button of the project status report, in the bar above the report.

    Expects:
    $period: \Leantime\Domain\Reports\Models\ReportPeriod
    $oob:    bool - true when it is sent along with a new report body, so the button names the
             period that is shown.

    Same control as the strategy/program report decks: one pill with the resolved range.
    hx-sync: a second pick stops the first one, so the button and the report can't end up on
    different periods.
--}}
<div class="lt-tabs-actions" id="reportPeriod" hx-sync="this:replace" @if (! empty($oob)) hx-swap-oob="true" @endif>
    <x-global::periodpicker
        :period="$period"
        :url="BASE_URL.'/reports/project'"
        :hxUrl="BASE_URL.'/hx/reports/projectReport/get'"
        target="#reportBody"
        :hints="[
            \Leantime\Domain\Reports\Models\ReportPeriod::PRESET_LAST_QUARTER => __('stakeholder.period.default_hint'),
            \Leantime\Domain\Reports\Models\ReportPeriod::PRESET_THIS_QUARTER => __('stakeholder.period.in_progress_hint'),
            \Leantime\Domain\Reports\Models\ReportPeriod::PRESET_NEXT_QUARTER => __('stakeholder.period.upcoming_hint'),
        ]" />
</div>
