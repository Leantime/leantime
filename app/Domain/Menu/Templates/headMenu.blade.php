@php use Leantime\Domain\Auth\Models\Roles; @endphp
@dispatchEvent('beforeHeadMenu')

<ul class="headmenu pull-right">
    <x-search::searchBar />

    @dispatchEvent('insideHeadMenu')

    @include('timesheets::partials.stopwatch', [
               'onTheClock' => $onTheClock
           ])

    {{-- Plugin news is shown to manager-level roles and above. --}}
    @if (\Leantime\Domain\Auth\Models\Roles::isAtLeast(session('userdata.role'), \Leantime\Domain\Auth\Models\Roles::$manager))
        <x-global::actions.dropdown variant="panel" as="li" menu-class="tw-p-m tw-h-screen tw-overflow-y-auto" menu-id="pluginNewsDropdown" class="notificationDropdown appsLink" keep-open :ariaLabel="__('popover.latest_plugins')">
            <x-slot:trigger class="profileHandler newsDropDownHandler" hx-get="{{ BASE_URL }}/plugins/marketplaceplugins/getLatest" hx-target="#pluginNewsDropdown" hx-indicator=".htmx-news-indicator" hx-trigger="click" preload="mouseover" data-tippy-content="{{ __('popover.latest_plugins') }}"><i class="fa-solid fa-puzzle-piece" aria-hidden="true"></i></x-slot:trigger>
            <div class="htmx-indicator htmx-news-indicator">
                <x-global::loadingText type="text" count="3" includeHeadline="true" />
            </div>

        </x-global::actions.dropdown>
    @endif

    <x-global::actions.dropdown variant="panel" as="li" menu-class="tw-p-m tw-h-screen tw-overflow-y-auto" menu-id="newsDropdown" class="notificationDropdown" keep-open :ariaLabel="__('popover.latest_updates')">
        <x-slot:trigger class="profileHandler newsDropDownHandler" hx-get="{{ BASE_URL }}/notifications/news/get" hx-target="#newsDropdown" hx-indicator=".htmx-news-indicator" hx-trigger="click" preload="mouseover" data-tippy-content="{{ __('popover.latest_updates') }}">
            <span class="fa-solid fa-bolt-lightning" aria-hidden="true"></span>
            <span hx-get="{{ BASE_URL }}/notifications/news-badge/get" hx-trigger="load" hx-target="this"></span>
        </x-slot:trigger>
        <div class="htmx-indicator htmx-news-indicator">
            <x-global::loadingText type="text" count="3" includeHeadline="true" />
        </div>

    </x-global::actions.dropdown>

    <x-global::actions.dropdown variant="panel" as="li" menu-id="notificationsDropdown" class="notificationDropdown" keep-open :ariaLabel="__('popover.notifications')">
        <x-slot:trigger class="profileHandler notificationHandler" data-tippy-content="{{ __('popover.notifications') }}">
            <span class="fa-solid fa-bell" aria-hidden="true"></span>
            @if($newNotificationCount>0)
                <span class='notificationCounter'>{{ $newNotificationCount }}</span>
            @endif
        </x-slot:trigger>
        <div class='dropdownTabs'>
            <a
                href='javascript:void(0);'
                class='notifcationTabs active'
                id="notificationsListLink"
                onclick="toggleNotificationTabs('notifications')"
            >{{ sprintf(__('label.notifications_count'), $totalNewNotifications) }}</a>
            <a
                href='javascript:void(0);'
                class='notifcationTabs'
                id="mentionsListLink"
                onclick="toggleNotificationTabs('mentions')"
            >{{ sprintf(__('label.mentions_count'), $totalNewMentions) }}</a>
        </div>

        {{-- "Set a quick plan for tomorrow?", near the end of the work day. Asked for each time the bell opens. --}}
        <x-global::hx :for="\Leantime\Domain\Notifications\Hxcontrollers\QuickPlan::class" wrapperId="quickPlanBell" trigger="click from:.notificationHandler" loader="none" indicator="#quickPlanBell" />

        <div class="scroll-wrapper">

            <ul id='notificationsList' class='notificationViewLists'>
                @if ($totalNotificationCount === 0)
                    <p style='padding: 10px'>{{ __('text.no_notifications') }}</p>
                @endif

                @foreach ($notifications as $notif)
                    @if ($notif['type'] == 'mention')
                        @continue
                    @endif

                    <li
                        @if ($notif['read'] == 0)
                            class='new'
                        @endif
                        data-url="{{ $notif['url'] }}"
                        data-id="{{ $notif['id'] }}"
                    >
                        <a href="{{ $notif['url'] }}" data-notification-type="{{ $notif['type'] ?? '' }}" data-notification-module="{{ $notif['module'] ?? '' }}">
                            <span class="notificationProfileImage">
                                @if (($notif['type'] ?? '') === 'morning_summary')
                                    {{-- Nobody sent the summary, so it gets the to-do icon instead of a photo --}}
                                    <span class="notificationIcon"><i class="fa-solid fa-list-check" aria-hidden="true"></i></span>
                                @elseif (($notif['type'] ?? '') === 'weekly_summary')
                                    <span class="notificationIcon"><i class="fa-solid fa-calendar-week" aria-hidden="true"></i></span>
                                @else
                                    <img src="{{ BASE_URL }}/api/users?profileImage={{ $notif['authorId'] }}" loading="lazy" alt=""/>
                                @endif
                            </span>
                            <span class="notificationDate">
                                @if (! empty($notif['pinned']))
                                    {{-- Today's summary (morning or weekly) stays on top until the person's next local midnight --}}
                                    <span class="notificationPinned"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i> {{ __('reminders.pinned_today') }} ·</span>
                                @endif
                                {{ format($notif['datetime'])->date() }}
                                {{ format($notif['datetime'])->time() }}
                            </span>
                            <span class="notificationTitle">{!! strip_tags($tpl->convertRelativePaths($notif['message'])) !!}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

            <ul id='mentionsList' style='display:none;' class='notificationViewLists'>
                @if ($totalMentionCount === 0)
                    <p style="padding: 10px">{{ __('text.no_notifications') }}</p>
                @endif

                @foreach ($notifications as $notif)
                    @if ($notif['type'] != 'mention')
                        @continue
                    @endif

                    <li
                        @if ($notif['read'] == 0)
                            class='new'
                        @endif
                        data-url="{{ $notif['url'] }}"
                        data-id="{{ $notif['id'] }}"
                    >
                        <a href="{{ $notif['url'] }}" data-notification-type="{{ $notif['type'] ?? '' }}" data-notification-module="{{ $notif['module'] ?? '' }}">
                            <span class="notificationProfileImage">
                                <img src="{{ BASE_URL }}/api/users?profileImage={{ $notif['authorId'] }}" loading="lazy" alt=""/>
                            </span>
                            <span class="notificationDate">
                                {{ format($notif['datetime'])->date() }}
                                {{ format($notif['datetime'])->time() }}
                            </span>
                            <span class="notificationTitle">{!! strip_tags($tpl->convertRelativePaths($notif['message'])) !!}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

        </div>

    </x-global::actions.dropdown>

    <x-global::actions.dropdown variant="panel" as="li" menu-as="ul" menu-class="pull-right" class="userloggedinfo" :ariaLabel="__('popover.help')">
        <x-slot:trigger data-tippy-content="{{ __('popover.help') }}"><span class="fa-solid fa-question-circle" aria-hidden="true"></span></x-slot:trigger>
        <li class="nav-header">
            {{ __("headline.support") }}
        </li>
        @if (\Leantime\Domain\Help\Services\HelpGuide::enabled())
        <li>
            <a href="javascript:void(0);" data-lt-help-guide-page>
                {!! __("menu.help_for_this_page") !!}
            </a>
        </li>
        @endif
        <li>
            <a href='https://docs.leantime.io/' target="_blank">
                {!! __("menu.knowledge_base") !!}
                </a>
        </li>
        <li>
            <a href='https://github.com/Leantime/leantime/issues' target="_blank">
                {!! __("menu.submit_bug") !!}
            </a>
        </li>
        <li class="nav-header border">{!! __("menu.leantime_community") !!}</li>
        <li>
            <a href='https://discord.gg/4zMzJtAq9z' target="_blank">
                {!! __("menu.community") !!}
            </a>
        </li>
        <li>
            <a href='https://leantime.io/contact-us' target="_blank">
                {!! __("menu.contact_us") !!}
            </a>
        </li>
        <li class="nav-header border">{{ __('label.system', 'System') }}</li>
        <li><a href="https://github.com/Leantime/leantime/releases" target="_blank">Leantime V{{ app(\Leantime\Core\Configuration\AppSettings::class)->appVersion }}</a></li>

    </x-global::actions.dropdown>

    <li>
        <div class="userloggedinfo">

            @include("auth::partials.loginInfo")

        </div>

        @dispatchEvent('afterUser')

    </li>

    @dispatchEvent('beforeHeadMenuClose')

</ul>

<ul class="headmenu work-modes" style="height: 50px; float: left;">

    @dispatchEvent('afterHeadMenuOpen')
    <li>
        @include('menu::projectSelector')
    </li>
    <li>
        <a
            href="{{ BASE_URL }}/dashboard/home"
            @if ($menuType == 'personal')
                class="active"
            @endif
            data-tippy-content="{{ __('popover.my_work') }}"
        >{!! __('menu.my_work') !!}</a>
    </li>
    {{-- companyLink: the first company page the user may open (HeadMenu composer) --}}
    @if ($companyLink !== null)
        <li>
            <a
                href="{{ BASE_URL }}{{ $companyLink }}"
                @if ($menuType == 'company')
                    class="active"
                @endif
                data-tippy-content="{{ __('popover.company') }}"
            >{!! __('menu.company') !!}</a>
        </li>
    @endif

</ul>



@dispatchEvent('afterHeadMenu')

@once
    @push('scripts')
        <script>
            function toggleNotificationTabs(active) {
                jQuery(".notifcationTabs").removeClass("active");
                jQuery('#' + active + 'ListLink').addClass("active");
                jQuery('.notificationViewLists').hide();
                jQuery('#' + active + 'List').show();
            }

            jQuery(document).ready(function () {
                jQuery('.notificationHandler').on('click', function () {
                    leantime.rpc('Notifications.Notifications.markRead', { id: 'all' })
                        .then(function () {
                            jQuery(".notificationViewLists li.new").removeClass("new");
                            jQuery(".notificationCounter").fadeOut();
                        })
                        .catch(function (e) { console.error('Could not mark notifications read', e); });
                });

                jQuery('#notificationsDropdown li').click(function (event) {
                    const url = new URL(jQuery(this).data('url'), window.location.href);

                    // What opens in a window opens over the page you are on. Its address names the dashboard,
                    // for emails and for a new tab.
                    if (url.hash.startsWith('#/') && url.href.startsWith(leantime.appUrl.replace(/\/$/, '') + '/dashboard/home#')) {
                        event.preventDefault();
                        jQuery(this).closest('.notificationDropdown').removeClass('open').children('.notificationHandler').attr('aria-expanded', 'false');
                        window.location.hash = url.hash;
                        return;
                    }

                    window.location.href = url.href;
                })
            });
        </script>
    @endpush
@endonce
