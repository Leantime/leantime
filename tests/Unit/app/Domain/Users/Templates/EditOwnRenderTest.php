<?php

namespace Unit\app\Domain\Users\Templates;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Plugins\Plugins;
use Leantime\Core\UI\Template;
use Leantime\Domain\Notifications\Models\EmailFrequency;
use Unit\TestCase;

/**
 * The settings tab of the own-profile page offers every hour of the day and preselects the
 * person's work hours. The notifications tab says what happens with email.
 */
final class EditOwnRenderTest extends TestCase
{
    use Stub;

    /**
     * The own-profile page with the given email frequency.
     *
     * @param  array{chosen: int, company: int, choices: array<int, string>}  $emailFrequency
     */
    private function page(array $emailFrequency): \DOMXPath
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
            'values' => ['firstname' => '', 'lastname' => '', 'user' => '', 'phone' => '', 'notifications' => 1, 'twoFAEnabled' => 0, 'jobTitle' => '', 'jobLevel' => '', 'department' => ''],
            'emailFrequency' => $emailFrequency,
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

        return new \DOMXPath($dom);
    }

    /**
     * Someone who chose nothing sees what happens for them, and a wait shorter than the company's
     * isn't offered: it would have no effect.
     */
    public function test_the_email_frequency_starts_with_the_company_setting(): void
    {
        $page = $this->page(['chosen' => 0, 'company' => 43200, 'choices' => EmailFrequency::choicesFrom(43200)]);

        $options = $page->query("//select[@name='messagesfrequency']/option");
        $values = array_map(fn (\DOMElement $option): string => $option->getAttribute('value'), iterator_to_array($options));

        $this->assertSame(['', '43200', '86400', '172800', '604800'], $values);
        $this->assertSame(0, $page->query("//select[@name='messagesfrequency']/option[@selected]")->length);
    }

    public function test_an_own_email_frequency_is_selected(): void
    {
        $page = $this->page(['chosen' => 21600, 'company' => 900, 'choices' => EmailFrequency::choicesFrom(900)]);

        $selected = $page->query("//select[@name='messagesfrequency']/option[@selected]");
        $this->assertSame(1, $selected->length);
        $this->assertSame('21600', $selected->item(0)->getAttribute('value'));
    }

    public function test_the_work_hours_are_preselected(): void
    {
        $page = $this->page(['chosen' => 0, 'company' => 900, 'choices' => EmailFrequency::choicesFrom(0)]);

        foreach (['workStart' => '0', 'workEnd' => '17'] as $field => $hour) {
            $this->assertSame(24, $page->query("//div[@id='settings']//select[@name='{$field}']/option")->length);
            $selected = $page->query("//select[@name='{$field}']/option[@selected]");
            $this->assertSame(1, $selected->length);
            $this->assertSame($hour, $selected->item(0)->getAttribute('value'));
            $this->assertNotSame('', trim($selected->item(0)->textContent));
        }
    }
}
