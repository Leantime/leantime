<?php

namespace Unit\app\Domain\Users\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Unit\TestCase;

/**
 * The settings tab of the own-profile page offers every hour of the day and preselects the
 * person's work hours.
 */
final class EditOwnRenderTest extends TestCase
{
    use Stub;

    public function test_the_work_hours_are_preselected(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        // The view factory discovers plugin composer paths, which needs the database.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $tpl = $this->make(Template::class, [
            'displayNotification' => '',
            'dispatchTplEvent' => null,
            '__' => fn ($key) => $key,
        ]);
        view()->share('tpl', $tpl);

        $html = view('users::editOwn', [
            'layout' => 'global::layouts.blank',
            'user' => ['id' => 1, 'modified' => ''],
            'values' => ['firstname' => '', 'lastname' => '', 'user' => '', 'phone' => '', 'notifications' => 1, 'twoFAEnabled' => 0, 'jobTitle' => '', 'jobLevel' => '', 'department' => '', 'messagesfrequency' => 3600],
            'languageList' => [], 'userLang' => 'en-US', 'dateFormat' => '', 'timeFormat' => '',
            'dateTimeValues' => ['dates' => [], 'times' => []],
            'timezone' => 'UTC', 'timezoneOptions' => [], 'workStart' => 0, 'workEnd' => 17,
            'availableThemes' => [], 'availableFonts' => [], 'availableColorSchemes' => [],
            'userTheme' => 'default', 'themeFont' => 'Roboto', 'userColorMode' => 'light', 'userColorScheme' => 'themeDefault',
            'notificationCategories' => [], 'enabledEventTypes' => [], 'projectNotificationLevels' => [],
            'companyDefaultRelevance' => 'all', 'relevanceLevels' => [], 'userProjects' => [],
            'webhookUrl' => '', 'webhookEnabled' => false, 'pushEnabled' => true,
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $page = new \DOMXPath($dom);

        foreach (['workStart' => '0', 'workEnd' => '17'] as $field => $hour) {
            $this->assertSame(24, $page->query("//div[@id='settings']//select[@name='{$field}']/option")->length);
            $selected = $page->query("//select[@name='{$field}']/option[@selected]");
            $this->assertSame(1, $selected->length);
            $this->assertSame($hour, $selected->item(0)->getAttribute('value'));
            $this->assertNotSame('', trim($selected->item(0)->textContent));
        }
    }
}
