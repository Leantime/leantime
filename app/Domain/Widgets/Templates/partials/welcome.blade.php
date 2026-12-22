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

{{-- The box fits its content (Widgetcontroller.js) on a grid of 30px rows, so the gap above the
     widgets below comes in steps. The greeting's top padding places the tiles so the gap is 32px
     (6 rows in English); the bottom padding keeps at least 23px (with the grid's 15px margin)
     whatever the labels do, and leaves 9px before the box needs another row. --}}
<div class="welcome-widget" style="padding-bottom:8px">

    <div style="padding:0px 0px">
        <div style="font-size:18px; color:var(--main-titles-color); padding-bottom:15px; padding-top:19px">
            👋 {{ __('text.hi') }} {{ session()->get("userdata.name") }}

            <div class="tw-float-right">
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/users/editOwn#theme" contentRole="link" style="color:var(--main-titles-color); padding:0px; width:31px; line-height:31px; text-align: center;" data-tippy-content="{{ __('text.update_theme') }}" :ariaLabel="__('text.update_theme')">
                    <i class="fa-solid fa-palette"></i>
                </x-global::forms.button>

                <x-global::forms.button tag="a" link="#/widgets/widgetManager" contentRole="link" style="color:var(--main-titles-color); padding:0px; width:31px; line-height:31px; text-align: center;" data-tippy-content="{{ __('text.update_dashboard') }}" :ariaLabel="__('text.update_dashboard')">
                    <span class="fa fa-fw fa-cogs"></span>
                    @if($showSettingsIndicator)
                        <span class='new-indicator'></span>
                    @endif
                </x-global::forms.button>
            </div>
        </div>

        {{-- Every tile always shows, so people learn what each one counts. A tile with nothing
             to count is muted (is-muted), so a zero reads as quiet, not as a score. The
             scheduled tile is muted only when nothing is scheduled today: "0/1" stays as is. --}}
        <div class="tw-flex tw-gap-x-[10px]">

            <div @class(['bigNumberBox tw-flex-1 tw-flex-grow', 'is-muted' => (int) $totalTodayCount === 0])>
                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">⏱️ {{ $doneTodayCount }}/{{ $totalTodayCount }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.timeboxed_completed") }}</div>
                </div>
            </div>

            <div @class(['bigNumberBox tw-flex-1 tw-flex-grow', 'is-muted' => (int) $closedTicketsCount === 0])>
                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">🥳 {{ $closedTicketsCount }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.tasks_completed") }}</div>
                </div>
            </div>

            <div @class(['bigNumberBox tw-flex-1 tw-flex-grow', 'is-muted' => (int) $totalTickets === 0])>

                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">📥 {{ $totalTickets }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.tasks_left") }}</div>
                </div>
            </div>

            <div @class(['bigNumberBox tw-flex-1 tw-flex-grow', 'is-muted' => (int) $ticketsInGoals === 0])>

                <div class="bigNumberBoxInner">
                    <div class="bigNumberBoxNumber">🎯 {{ $ticketsInGoals }} </div>
                    <div class="bigNumberBoxText">{{ __("welcome_widget.goals_contributing_to") }}</div>
                </div>
            </div>

        </div>
    </div>

    <div class="clear"></div>

    @dispatchEvent('afterWelcomeMessage')

    <div class="clear"></div>

</div>

@dispatchEvent('afterWelcomeMessageBox')
