<?php

namespace Leantime\Domain\Notifications\Hxcontrollers;

use Leantime\Core\Controller\HtmxController;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Notifications\Services\Reminders as ReminderService;
use Leantime\Domain\Notifications\Services\ReminderSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Morning summary", "Weekly summary" and "To-do reminders" in the Notifications tab of your own
 * settings: each summary on or off with its time (in your timezone), the weekly day and look-back,
 * and how often to-dos remind you by default. Saves for the signed-in person only.
 *
 * Each section saves on change and gets back fragment "saved": its own "Saved." (or what went
 * wrong) and the weekly "with your morning summary" note, swapped out of band so the fields the
 * person is in are never replaced.
 * People who can see company settings also get the scheduler warning here when reminders
 * aren't going out.
 *
 * Saving only accepts POST: the Frontcontroller dispatches these actions on GET too, and a GET
 * skips the request-origin check.
 */
class SummarySettings extends HtmxController
{
    protected static string $view = 'notifications::partials.summarySettings';

    /** Sections of the form; the one that changed gets the status line. */
    private const SECTIONS = ['morning', 'weekly', 'reminders'];

    private ReminderService $reminders;

    private ReminderSettings $settings;

    public function init(ReminderService $reminders, ReminderSettings $settings): void
    {
        $this->reminders = $reminders;
        $this->settings = $settings;
    }

    public function get(): void
    {
        $this->assignVariables();
    }

    public function save(): string|Response
    {
        if (! $this->incomingRequest->isMethod('POST')) {
            return $this->tpl->emptyResponse(405);
        }

        $request = $this->incomingRequest->request;
        $section = (string) $request->get('section', '');
        $this->tpl->assign('section', in_array($section, self::SECTIONS, true) ? $section : 'morning');

        try {
            // This form always sends the weekly fields. A post without them (a settings page still
            // open from before the weekly summary existed) leaves the saved weekly choices alone.
            $weeklyDay = $request->get('weeklyDay');

            // A time field that's hidden (its summary off, or the weekly time while the morning
            // summary sets it) can't be corrected, so an empty or broken one keeps the saved time
            // instead of failing the whole save. A visible one still has to be valid.
            $summaryOn = $request->get('summary') === '1';
            $weeklyOn = $request->has('weekly') ? $request->get('weekly') === '1' : null;
            $stored = $this->reminders->getSettings();
            $summaryTime = (string) $request->get('summaryTime', '');
            if (! $summaryOn && ! ReminderSettings::isValidTime($summaryTime)) {
                $summaryTime = $stored['summaryTime'];
            }
            $weeklyTime = $request->has('weeklyTime') ? (string) $request->get('weeklyTime') : null;
            if ($weeklyTime !== null && ($summaryOn || $weeklyOn === false) && ! ReminderSettings::isValidTime($weeklyTime)) {
                $weeklyTime = $stored['weeklyTime'];
            }

            $this->reminders->saveSettings(
                $summaryOn,
                $summaryTime,
                (string) $request->get('taskPreset', ''),
                $weeklyOn,
                $weeklyDay === null ? null : (ReminderSettings::isValidDay((string) $weeklyDay) ? (int) $weeklyDay : 0),
                $weeklyTime,
                $request->has('weeklyLookBack') ? $request->get('weeklyLookBack') === '1' : null,
            );
            $this->tpl->assign('savedMessage', $this->language->__('reminders.settings_saved'));
        } catch (ValidationException) {
            $this->tpl->assign('errorMessage', $this->language->__('reminders.settings_not_saved'));
        }

        $this->assignVariables();

        return 'saved';
    }

    private function assignVariables(): void
    {
        $settings = $this->reminders->getSettings();
        $this->tpl->assign('settings', $settings);
        $this->tpl->assign('morningTime', ReminderSettings::formatTime($settings['summaryTime'], $this->settings->timeFormat((int) session('userdata.id'))));
        $this->tpl->assign('presets', ReminderSettings::PRESETS);
        $dayNames = explode(',', (string) $this->language->__('language.dayNames'));
        $this->tpl->assign('weekDays', array_combine(range(1, 7), array_map(fn (int $day): string => trim($dayNames[$day % 7] ?? (string) $day), range(1, 7))));
        $this->tpl->assign('showSchedulerWarning', $this->reminders->canManageWorkspace() && $this->reminders->schedulerLooksStopped());
    }
}
