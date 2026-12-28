{{-- Project settings → Statuses: the to-do statuses, one row each, in board order. --}}
<form action="{{ BASE_URL }}/projects/showProject/{{ $project['id'] }}#todosettings" method="post">
    <input type="hidden" name="labelsRevision" value="{{ $todoStatusRevision ?? '' }}" />
    <x-global::settings.section :title="__('headlines.statuses_and_columns')" :count="count($todoStatus)" :list="false"
        :description="sprintf(__('text.statuses_and_columns_help'), __('label.reportType'))">
        <div class="lt-settings-status-list">
            <div class="lt-settings-status lt-settings-status-head" aria-hidden="true">
                <span>{{ __('label.sortindex') }}</span>
                <span>{{ __('label.name') }}</span>
                <span>{{ __('label.color') }}</span>
                <span>{{ __('label.reportType') }}</span>
                <span>{{ __('label.board') }}</span>
            </div>
            <ul class="lt-list lt-settings-statuses" id="todoStatusList">
                @foreach ($todoStatus as $key => $ticketStatus)
                    <li>@include('projects::settings.statusRow', ['key' => $key, 'status' => $ticketStatus])</li>
                @endforeach
            </ul>
        </div>
        <a href="javascript:void(0);" onclick="leantime.projectsController.addToDoStatus();" class="quickAddLink">{!! __('links.add_status') !!}</a>
        <x-slot:footer>
            <x-global::forms.button tag="input" inputType="submit" :labelText="__('buttons.save')" name="submitSettings" contentRole="primary" />
        </x-slot:footer>
    </x-global::settings.section>
</form>
