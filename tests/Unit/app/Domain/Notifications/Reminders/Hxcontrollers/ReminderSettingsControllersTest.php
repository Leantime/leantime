<?php

namespace Unit\app\Domain\Notifications\Reminders\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Notifications\Hxcontrollers\SummarySettings;
use Leantime\Domain\Notifications\Hxcontrollers\WorkspaceReminders;
use Leantime\Domain\Notifications\Services\Reminders;
use Leantime\Domain\Notifications\Services\ReminderSettings;
use Leantime\Domain\Setting\Permissions\SettingPermissions;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * "Morning summary" in your own settings and "Reminders" in company settings. Both save only on
 * POST (the Frontcontroller dispatches GET to custom actions too, and the origin check skips GET).
 * The workspace switch needs company settings rights; the scheduler warning only shows to people
 * who have them.
 */
final class ReminderSettingsControllersTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var array<string, mixed> what the controller handed the template */
    private array $assigned = [];

    /** @var array<int, array> calls that changed something */
    private array $changes = [];

    private bool $manager = false;

    private bool $stopped = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assigned = [];
        $this->changes = [];
        $this->manager = false;
        $this->stopped = true;
    }

    private function reminders(): Reminders
    {
        return $this->make(Reminders::class, [
            'getSettings' => fn (): array => ['summary' => true, 'summaryTime' => '08:00', 'taskPreset' => 'default', 'timezone' => 'America/New_York',
                'weekly' => true, 'weeklyDay' => 1, 'weeklyTime' => '08:00', 'weeklyLookBack' => true, 'workspaceEnabled' => true],
            'saveSettings' => function (?bool $summary = null, ?string $summaryTime = null, ?string $taskPreset = null, ?bool $weekly = null, ?int $weeklyDay = null, ?string $weeklyTime = null, ?bool $weeklyLookBack = null): array {
                if ($summaryTime !== null && preg_match('/^\d\d:\d\d$/', $summaryTime) !== 1) {
                    throw new ValidationException(['summaryTime' => ['Use a time like 08:00.']]);
                }
                if ($weeklyDay !== null && ($weeklyDay < 1 || $weeklyDay > 7)) {
                    throw new ValidationException(['weeklyDay' => ['Use a day from 1 to 7.']]);
                }
                $this->changes[] = $weekly === null && $weeklyDay === null && $weeklyTime === null && $weeklyLookBack === null
                    ? ['saveSettings', $summary, $summaryTime, $taskPreset]
                    : ['saveSettings', $summary, $summaryTime, $taskPreset, $weekly, $weeklyDay, $weeklyTime, $weeklyLookBack];

                return [];
            },
            'setWorkspaceEnabled' => function (bool $enabled): bool {
                $this->changes[] = ['setWorkspaceEnabled', $enabled];

                return true;
            },
            'canManageWorkspace' => fn (): bool => $this->manager,
            'schedulerLooksStopped' => fn (): bool => $this->stopped,
        ]);
    }

    /**
     * @template T
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function controller(string $class, string $method, array $parameters = []): object
    {
        $request = IncomingRequest::create('/hx/notifications/x/save', $method, $parameters);
        $tpl = $this->make(Template::class, [
            'emptyResponse' => fn ($code = 200): Response => new Response('', $code),
            'assign' => function ($name, $value): void {
                $this->assigned[$name] = $value;
            },
        ]);
        $language = $this->make(Language::class, ['__' => fn (string $key): string => $key === 'language.dayNames' ? 'Sunday,Monday,Tuesday,Wednesday,Thursday,Friday,Saturday' : $key]);

        $controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl, 'language' => $language] as $property => $value) {
            $reflection = new \ReflectionProperty($class, $property);
            $reflection->setValue($controller, $value);
        }
        if ($class === SummarySettings::class) {
            $controller->init($this->reminders(), $this->make(ReminderSettings::class, [
                'timeFormat' => fn (int $userId): string => 'h:i A',
                'quickPlanOn' => true,
                'saveQuickPlan' => function (int $userId, bool $on): void {
                    $this->changes[] = ['saveQuickPlan', $userId, $on];
                },
            ]));
        } else {
            $controller->init($this->reminders());
        }

        return $controller;
    }

    public function test_saving_your_summary_settings_needs_post(): void
    {
        $response = $this->controller(SummarySettings::class, 'GET', ['summary' => '0'])->save();

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame([], $this->changes);
    }

    public function test_saving_your_summary_settings_passes_the_form_values(): void
    {
        $fragment = $this->controller(SummarySettings::class, 'POST', ['summary' => '0', 'summaryTime' => '07:30', 'taskPreset' => 'less', 'section' => 'reminders'])->save();

        $this->assertSame('saved', $fragment, 'only the status lines come back, so the fields keep focus');
        $this->assertSame('reminders', $this->assigned['section'], 'the section that changed gets the status line');
        $this->assertSame('8:00 AM', $this->assigned['morningTime'], 'for the weekly "with your morning summary" note');
        $this->assertSame([['saveSettings', false, '07:30', 'less']], $this->changes);
        $this->assertSame('reminders.settings_saved', $this->assigned['savedMessage']);
        $this->assertSame('America/New_York', $this->assigned['settings']['timezone'], 'the form shows the timezone');
    }

    public function test_the_weekly_summary_fields_are_saved_with_the_rest(): void
    {
        $this->controller(SummarySettings::class, 'POST', [
            'summary' => '1', 'summaryTime' => '08:00', 'taskPreset' => 'default',
            'weekly' => '0', 'weeklyDay' => '5', 'weeklyTime' => '16:30', 'weeklyLookBack' => '0',
        ])->save();

        $this->assertSame([['saveSettings', true, '08:00', 'default', false, 5, '16:30', false]], $this->changes);
        $this->assertSame([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'], $this->assigned['weekDays']);
    }

    public function test_a_day_that_isn_t_one_says_so_and_saves_nothing(): void
    {
        $this->controller(SummarySettings::class, 'POST', ['summary' => '1', 'summaryTime' => '08:00', 'taskPreset' => 'default', 'weeklyDay' => '8', 'weeklyTime' => '08:00'])->save();

        $this->assertSame([], $this->changes);
        $this->assertSame('reminders.settings_not_saved', $this->assigned['errorMessage']);
    }

    public function test_a_bad_time_says_so_and_saves_nothing(): void
    {
        $this->controller(SummarySettings::class, 'POST', ['summary' => '1', 'summaryTime' => '7pm', 'taskPreset' => 'default'])->save();

        $this->assertSame([], $this->changes);
        $this->assertSame('reminders.settings_not_saved', $this->assigned['errorMessage']);
        $this->assertArrayNotHasKey('savedMessage', $this->assigned);
    }

    public function test_a_hidden_empty_time_keeps_the_saved_one_instead_of_failing_the_save(): void
    {
        // Morning summary switched off with its time cleared: the hidden field keeps 08:00.
        $this->controller(SummarySettings::class, 'POST', [
            'summary' => '0', 'summaryTime' => '', 'taskPreset' => 'default',
            'weekly' => '1', 'weeklyDay' => '1', 'weeklyTime' => '09:00', 'weeklyLookBack' => '1',
        ])->save();
        // Morning summary on, so the weekly time is hidden: an empty one keeps 08:00 too.
        $this->controller(SummarySettings::class, 'POST', [
            'summary' => '1', 'summaryTime' => '07:00', 'taskPreset' => 'default',
            'weekly' => '1', 'weeklyDay' => '1', 'weeklyTime' => '', 'weeklyLookBack' => '1',
        ])->save();

        $this->assertSame([
            ['saveSettings', false, '08:00', 'default', true, 1, '09:00', true],
            ['saveSettings', true, '07:00', 'default', true, 1, '08:00', true],
        ], $this->changes);
        $this->assertArrayNotHasKey('errorMessage', $this->assigned);
    }

    public function test_a_visible_empty_time_still_says_so(): void
    {
        $this->controller(SummarySettings::class, 'POST', ['summary' => '1', 'summaryTime' => '', 'taskPreset' => 'default'])->save();

        $this->assertSame([], $this->changes);
        $this->assertSame('reminders.settings_not_saved', $this->assigned['errorMessage']);
    }

    public function test_the_quick_plan_switch_saves_for_the_signed_in_person(): void
    {
        session(['userdata' => ['id' => 7]]);
        $form = ['summary' => '1', 'summaryTime' => '08:00', 'taskPreset' => 'default', 'section' => 'quickPlan'];

        $this->controller(SummarySettings::class, 'POST', $form + ['quickPlan' => '0'])->save();
        $this->assertContains(['saveQuickPlan', 7, false], $this->changes);
        $this->assertSame('quickPlan', $this->assigned['section']);

        // A settings page still open from before the switch existed leaves the choice alone.
        $this->changes = [];
        $this->controller(SummarySettings::class, 'POST', $form)->save();
        $this->assertNotContains('saveQuickPlan', array_column($this->changes, 0));
    }

    public function test_the_scheduler_warning_shows_only_to_company_settings_people_and_only_when_stopped(): void
    {
        $this->controller(SummarySettings::class, 'GET')->get();
        $this->assertFalse($this->assigned['showSchedulerWarning'], 'not for everyone');

        $this->manager = true;
        $this->controller(SummarySettings::class, 'GET')->get();
        $this->assertTrue($this->assigned['showSchedulerWarning']);

        $this->stopped = false;
        $this->controller(SummarySettings::class, 'GET')->get();
        $this->assertFalse($this->assigned['showSchedulerWarning'], 'not when the scheduler ran in the last hour');
    }

    public function test_the_workspace_switch_needs_company_settings_rights_and_post(): void
    {
        $this->assertPermission(WorkspaceReminders::class, 'get', SettingPermissions::COMPANY_VIEW);
        $this->assertPermission(WorkspaceReminders::class, 'save', SettingPermissions::COMPANY_EDIT);

        $this->assertSame(405, $this->controller(WorkspaceReminders::class, 'GET', ['enabled' => '0'])->save()->getStatusCode());
        $this->assertSame([], $this->changes);

        $this->controller(WorkspaceReminders::class, 'POST', ['enabled' => '0'])->save();
        $this->controller(WorkspaceReminders::class, 'POST', ['enabled' => '1'])->save();
        $this->assertSame([['setWorkspaceEnabled', false], ['setWorkspaceEnabled', true]], $this->changes);
    }

    public function test_company_settings_show_the_warning_when_the_scheduler_stopped(): void
    {
        $this->controller(WorkspaceReminders::class, 'GET')->get();
        $this->assertTrue($this->assigned['showSchedulerWarning']);

        $this->stopped = false;
        $this->controller(WorkspaceReminders::class, 'GET')->get();
        $this->assertFalse($this->assigned['showSchedulerWarning']);
    }

    /** @param  array<string, mixed>  $extra */
    private function renderSettings(string $fragment, array $extra = []): string
    {
        $plugins = $this->createMock(\Leantime\Core\Plugins\Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(\Leantime\Core\Plugins\Plugins::class, $plugins);

        return view('notifications::partials.summarySettings', $extra + [
            'settings' => ['summary' => true, 'summaryTime' => '08:02', 'taskPreset' => 'default', 'timezone' => 'UTC',
                'weekly' => true, 'weeklyDay' => 5, 'weeklyTime' => '16:47', 'weeklyLookBack' => false, 'workspaceEnabled' => true],
            'presets' => ['default', 'more', 'less', 'off'],
            'weekDays' => [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'],
            'showSchedulerWarning' => false,
            'quickPlanOn' => true,
            'morningTime' => '8:02 AM',
        ])->fragment($fragment);
    }

    public function test_the_time_field_takes_any_minute(): void
    {
        $html = $this->renderSettings('form');

        $this->assertMatchesRegularExpression('/<input type="time"[^>]*value="08:02"[^>]*step="60"/', $html, 'the server takes any HH:MM, so the field does too');
        $this->assertMatchesRegularExpression('/<input type="time" name="weeklyTime"[^>]*value="16:47"[^>]*step="60"/', $html);
        $this->assertMatchesRegularExpression('/<option value="5"\s+selected[^>]*>Friday<\/option>/', $html, 'the weekly day is selected');
        $this->assertMatchesRegularExpression('/<input type="hidden" name="weeklyLookBack" value="0"/', $html, 'unticking the look-back still sends a value');
    }

    public function test_each_section_saves_on_change_without_a_save_button(): void
    {
        $html = $this->renderSettings('form');

        $this->assertSame(4, preg_match_all('/hx-trigger="change" hx-swap="none"/', $html), 'morning, weekly, quick plan and to-do reminders each save on change, without replacing the fields');
        $this->assertSame(4, preg_match_all('/hx-sync="#reminderSettingsForm:queue last"/', $html), 'the sections share one queue, so the last save carries the latest choices');
        foreach (['morning', 'weekly', 'quickPlan', 'reminders'] as $section) {
            $this->assertStringContainsString('hx-vals=\'{"section": "'.$section.'"}\'', $html);
        }
        $this->assertStringNotContainsString('type="submit"', $html, 'no second Save under the notifications form');
        $this->assertSame(4, preg_match_all('/class="lt-summary-status"[^>]*role="status"/', $html), 'a status line per section');
        $this->assertMatchesRegularExpression('/id="reminderWeeklyWithMorning">[^<]*8:02 AM/', $html, 'the note names the morning time the week comes with');
    }

    public function test_the_saved_reply_fills_only_the_changed_section_s_status(): void
    {
        $html = $this->renderSettings('saved', ['section' => 'weekly', 'savedMessage' => 'Saved.']);

        $this->assertMatchesRegularExpression('/<p id="reminderStatusWeekly" hx-swap-oob="innerHTML">\s*Saved\.\s*<\/p>/', $html);
        $this->assertMatchesRegularExpression('/<p id="reminderStatusMorning" hx-swap-oob="innerHTML">\s*<\/p>/', $html, 'the other sections are cleared');
        $this->assertMatchesRegularExpression('/<p id="reminderWeeklyWithMorning" hx-swap-oob="innerHTML">/', $html);
        $this->assertStringNotContainsString('<input', $html, 'no fields come back');

        $error = $this->renderSettings('saved', ['section' => 'morning', 'errorMessage' => 'Not saved.']);
        $this->assertMatchesRegularExpression('/<p id="reminderStatusMorning" hx-swap-oob="innerHTML"><span class="lt-summary-status-error">Not saved\.<\/span>/', $error);
    }

    public function test_viewers_get_the_open_to_do_s_menu_for_their_reminders_and_nothing_more(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Templates/showTicketModal.blade.php');
        $guard = fn (string $check, string $then): string => '~'.preg_quote($check, '~').'\s*'.preg_quote($then, '~').'~';

        $this->assertStringContainsString("@canany(['tickets.view', 'tickets.edit', 'tickets.delete', 'timesheets.create'], \$ticket->projectId)", $template, 'tickets.view opens the menu');
        $this->assertMatchesRegularExpression($guard("@canany(['tickets.edit', 'tickets.delete'], \$ticket->projectId)", '<li class="nav-header">'), $template, 'the To-do heading needs edit or delete');
        $this->assertMatchesRegularExpression($guard("@can('tickets.edit', \$ticket->projectId)", '<li><a href="#/tickets/moveTicket/'), $template, 'Move keeps its own check');
        $this->assertMatchesRegularExpression($guard("@can('tickets.delete', \$ticket->projectId)", '<li><a href="#/tickets/delTicket/'), $template, 'Delete keeps its own check');
        $this->assertMatchesRegularExpression($guard("@can('timesheets.create')", "@module('timesheets'"), $template, 'time tracking keeps its own check');
        $this->assertMatchesRegularExpression($guard("@can('tickets.view', \$ticket->projectId)", "@include('notifications::partials.taskReminderMenuMount'"), $template);
    }

    private function assertPermission(string $class, string $method, string $permission): void
    {
        $attributes = (new \ReflectionMethod($class, $method))->getAttributes(RequiresPermission::class);
        $this->assertCount(1, $attributes, $class.'::'.$method.' declares its permission');
        $declared = $attributes[0]->newInstance();
        $this->assertSame($permission, $declared->permission);
        $this->assertTrue($declared->global);
    }
}
