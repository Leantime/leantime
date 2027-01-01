{{--
    "Set a quick plan for tomorrow?" (Hxcontrollers\QuickPlan).

    "bell": the question above the notifications; empty when it isn't asked now.
    "body": the dialog's content, tomorrow's to-dos and the ones to pick from. Every pick saves at
    once and redraws it; its buttons are off meanwhile, so a second tap doesn't get lost.
--}}
@php
    $url = BASE_URL.'/hx/notifications/quickPlan';
    // A new to-do that didn't save: its form comes back open, with what was typed.
    $retry = isset($errorMessage) ? ($typed ?? null) : null;
@endphp

@fragment('bell')
@if ($ask ?? false)
    <x-global::feedback.alert :title="__('quickplan.title')" icon="fa-solid fa-calendar-day" class="lt-quick-plan-ask">
        {{ __('quickplan.bell_text') }}
        <x-slot:actions>
            <x-global::forms.button tag="a" link="#/notifications/quickPlan" contentRole="primary" scale="s">{{ __('quickplan.bell_pick') }}</x-global::forms.button>
            <x-global::forms.button contentRole="default" scale="s" inputType="button" hx-post="{{ $url }}/close" hx-target="#quickPlanBell" :hx-vals="json_encode(['day' => $date])">{{ __('quickplan.not_today') }}</x-global::forms.button>
        </x-slot:actions>
    </x-global::feedback.alert>
@endif
@endfragment

@fragment('body')
@isset($panel)
<div id="quickPlanBody" class="lt-coming-up lt-quick-plan" hx-target="this" hx-swap="outerHTML" hx-sync="this:drop" hx-disabled-elt="#quickPlanBody button" hx-vals="{{ json_encode(['day' => $panel['date']]) }}">
    @isset($errorMessage)
        <x-global::feedback.alert tone="warning">{{ $errorMessage }}</x-global::feedback.alert>
    @endisset

    {{-- After a pick the button that was used is gone, so focus goes to the day it changed. --}}
    <x-global::elements.board-column-header statusClass="label-default" id="quickPlanDay" tabindex="-1" :autofocus="($redrawn ?? false) && $retry === null">
        {{ $panel['day'] }} <x-global::elements.badge>{{ __('dates.tomorrow') }}</x-global::elements.badge>
    </x-global::elements.board-column-header>
    <div class="lt-quick-plan-day">
        @if ($panel['planned'] === [])
            <x-global::elements.empty-state compact :title="__('quickplan.empty_title')" :description="__('quickplan.empty_text')" />
        @else
            <ul class="lt-list" aria-labelledby="quickPlanDay">
                @foreach ($panel['planned'] as $row)
                    <x-global::elements.list-item :title="$row['title']">
                        {{ $row['why'] }}
                        @if ($row['canClear'])
                            <x-slot:trailing>
                                <x-global::forms.button icon="fa-solid fa-xmark" contentRole="ghost" scale="s" :ariaLabel="sprintf(__('quickplan.remove'), $row['title'])"
                                    hx-post="{{ $url }}/remove" :hx-vals="json_encode(['taskId' => $row['id']])" />
                            </x-slot:trailing>
                        @endif
                    </x-global::elements.list-item>
                @endforeach
            </ul>
        @endif
    </div>

    <h5 class="lt-coming-up-heading" id="quickPlanPick">{{ __('quickplan.pick_heading') }}</h5>
    @if ($panel['projects'] !== [])
        @php
            $pickedProject = ($retry['projectId'] ?? 0) ?: session('currentProject');
            $projectPicked = collect($panel['projects'])->contains('id', $pickedProject);
        @endphp
        <x-global::actions.add-toggle for="quickPlanNew" :expanded="$retry !== null" />
        <x-global::actions.add-panel id="quickPlanNew" :open="$retry !== null">
            <form class="lt-quick-plan-new" hx-post="{{ $url }}/addNew">
                <x-global::forms.text-input name="headline" required :value="$retry['headline'] ?? ''" :autofocus="$retry !== null" :aria-label="__('input.placeholders.what_are_you_working_on')" :placeholder="__('input.placeholders.what_are_you_working_on')" />
                {{-- No project picked yet (a strategy or program can't hold to-dos): ask instead of taking the first one. --}}
                <x-global::forms.select name="projectId" :required="! $projectPicked" :aria-label="__('label.project')">
                    @unless ($projectPicked)
                        <option value="" selected disabled>{{ __('input.placeholders.choose_project') }}</option>
                    @endunless
                    @foreach ($panel['projects'] as $project)
                        <option value="{{ $project['id'] }}" @selected($pickedProject == $project['id'])>{{ $project['name'] }}</option>
                    @endforeach
                </x-global::forms.select>
                <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.save') }}</x-global::forms.button>
                <x-global::forms.button inputType="button" data-lt-add-close>{{ __('buttons.cancel') }}</x-global::forms.button>
            </form>
        </x-global::actions.add-panel>
    @endif
    @if ($panel['suggestions'] === [])
        <p class="lt-coming-up-empty">{{ __('quickplan.pick_empty') }}</p>
    @else
        <ul class="lt-list" aria-labelledby="quickPlanPick">
            @foreach ($panel['suggestions'] as $row)
                <x-global::elements.list-item :title="$row['title']">
                    {{ $row['why'] }}
                    <x-slot:trailing>
                        <x-global::forms.button icon="fa-solid fa-plus" contentRole="ghost" scale="s" :ariaLabel="sprintf(__('quickplan.add'), $row['title'])"
                            hx-post="{{ $url }}/add" :hx-vals="json_encode(['taskId' => $row['id']])" />
                    </x-slot:trailing>
                </x-global::elements.list-item>
            @endforeach
        </ul>
    @endif

    <div class="lt-quick-plan-actions">
        @if ($panel['plannerUrl'])
            <a href="{{ $panel['plannerUrl'] }}">{{ __('quickplan.open_planner') }}</a>
        @elseif ($panel['calendarUrl'])
            <a href="{{ $panel['calendarUrl'] }}">{{ __('quickplan.open_calendar') }}</a>
        @endif
        <x-global::forms.button inputType="button" :contentRole="$panel['planned'] === [] ? 'default' : 'primary'"
            hx-post="{{ $url }}/close" hx-target="#quickPlanBell" hx-swap="innerHTML">{{ $panel['planned'] === [] ? __('quickplan.not_today') : __('quickplan.done') }}</x-global::forms.button>
    </div>
</div>
{{-- Something is planned now: the question behind the dialog goes, also when it's closed with the X. --}}
@if (($redrawn ?? false) && $panel['planned'] !== [])
    <div id="quickPlanBell" hx-swap-oob="innerHTML"></div>
@endif
@endisset
@endfragment
