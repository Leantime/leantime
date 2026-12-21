@props([
    'includeTitle' => true,
    'randomImage' => '',
    'totalTickets' => 0,
    'projectCount' => 0,
    'closedTicketsCount' => 0,
    'ticketsInGoals' => 0,
    'doneTodayCount' => 0,
    'totalTodayCount' => 0,
])

<div class="welcome-widget">

    <div style="padding:0px 0px">
        <div style="font-size:18px; color:var(--main-titles-color); padding-bottom:15px; padding-top:8px">
            👋 {{ __('text.hi') }} {{ session()->get("userdata.name") }}

            <div class="tw-float-right">
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/users/editOwn#theme" contentRole="link" style="color:var(--main-titles-color); padding:0px; width:31px; line-height:31px; text-align: center;" data-tippy-content="{{ __('text.update_theme') }}">
                    <i class="fa-solid fa-palette"></i>
                </x-global::forms.button>

                <x-global::forms.button tag="a" link="#/widgets/widgetManager" contentRole="link" style="color:var(--main-titles-color); padding:0px; width:31px; line-height:31px; text-align: center;" data-tippy-content="{{ __('text.update_dashboard') }}">
                    <span class="fa fa-fw fa-cogs"></span>
                    @if($showSettingsIndicator)
                        <span class='new-indicator'></span>
                    @endif
                </x-global::forms.button>
            </div>
        </div>

        @php
            // A count of zero stays hidden: "0 done" adds noise, not news, and the My To-Dos widget
            // has its own empty state. The scheduled tile shows while anything is scheduled today,
            // so "0/2" still tells you what is planned.
            $statCounts = [
                'scheduled' => (int) $totalTodayCount,
                'done' => (int) $closedTicketsCount,
                'left' => (int) $totalTickets,
                'goals' => (int) $ticketsInGoals,
            ];
        @endphp

        @if (array_sum($statCounts) > 0)
        {{-- Four equal columns: with a tile hidden the others keep their size and line up from the left. --}}
        <div class="tw-grid tw-grid-cols-4 tw-gap-x-[10px]">

            @if ($statCounts['scheduled'] > 0)
            <div class="bigNumberBox">
                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">⏱️ {{ $doneTodayCount }}/{{ $totalTodayCount }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.timeboxed_completed") }}</div>
                </div>
            </div>
            @endif

            @if ($statCounts['done'] > 0)
            <div class="bigNumberBox">
                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">🥳 {{ $closedTicketsCount }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.tasks_completed") }}</div>
                </div>
            </div>
            @endif

            @if ($statCounts['left'] > 0)
            <div class="bigNumberBox">

                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">📥 {{ $totalTickets }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.tasks_left") }}</div>
                </div>
            </div>
            @endif

            @if ($statCounts['goals'] > 0)
            <div class="bigNumberBox">

                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">🎯 {{ $ticketsInGoals }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.goals_contributing_to") }}</div>
                </div>
            </div>
            @endif

        </div>
        @endif
    </div>

    <div class="clear"></div>

    @dispatchEvent('afterWelcomeMessage')

    <div class="clear"></div>

</div>

@dispatchEvent('afterWelcomeMessageBox')
