{{--
    "Set a quick plan for tomorrow?" dialog (Controllers\QuickPlan), opened from the bell. The plan
    and the list to pick from redraw after each pick (partials.quickPlan, fragment "body").
--}}
<x-global::actions.modal-header :title="__('quickplan.title')" :description="__('quickplan.intro')" />

@include('notifications::partials.quickPlan')

<div class="lt-coming-up-footer">
    <span>{{ __('quickplan.footer') }}</span>
    <a href="{{ BASE_URL }}/users/editOwn#notifications">{{ __('reminders.panel_footer_link') }}</a>
</div>
