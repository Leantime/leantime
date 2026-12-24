<?php

/**
 * The calendar as a side app: one day in the panel on the right edge of every screen.
 */

use Leantime\Core\UI\SideApps\SideApp;
use Leantime\Core\UI\SideApps\SideAppRegistry;
use Leantime\Domain\Calendar\Events\CalendarDisplayUpdated;
use Leantime\Domain\Calendar\Permissions\CalendarPermissions;
use Leantime\Domain\Tickets\Events\TicketCreated;
use Leantime\Domain\Tickets\Events\TicketDeleted;
use Leantime\Domain\Tickets\Events\TicketUpdated;

app()->make(SideAppRegistry::class)->register(new SideApp(
    id: 'calendar',
    title: 'label.calendar',
    icon: 'fa-regular fa-calendar',
    endpoint: 'calendar/sideApp/get',
    order: 10,
    permission: CalendarPermissions::VIEW,
    // To-Dos with dates show on the calendar. "lt:ui:page.refreshed" follows a dialog save.
    refreshOn: [
        TicketCreated::class,
        TicketUpdated::class,
        TicketDeleted::class,
        CalendarDisplayUpdated::class,
        'lt:ui:page.refreshed',
    ],
    href: '/calendar/showMyCalendar',
));
