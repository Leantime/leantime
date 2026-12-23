<?php

namespace Unit\app\Domain\Widgets\Templates;

use DOMDocument;
use DOMXPath;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * My To-Dos shows the due date on tablets, while phones keep cards to the essentials. An
 * overdue to-do keeps a compact marker on phones too, so its due-date block says when it is
 * overdue (is-overdue), and mobile.css only hides the due date below 576px.
 */
final class TodoItemDueDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(ProjectModules::class, $this->allModulesOn());
    }

    public function test_an_overdue_to_do_marks_its_due_date_block(): void
    {
        $block = $this->dueDateBlock(['isOverdue' => true, 'dateToFinish' => '2026-12-16 22:59:59']);

        $this->assertStringContainsString('is-overdue', $block->getAttribute('class'));
        $this->assertStringContainsString('due-date-container', $block->getAttribute('class'));
    }

    public function test_a_to_do_that_is_not_overdue_has_no_marker(): void
    {
        $block = $this->dueDateBlock(['isOverdue' => false, 'dateToFinish' => '2026-12-30 07:59:59']);

        $this->assertStringNotContainsString('is-overdue', $block->getAttribute('class'));
    }

    public function test_tablets_show_the_due_date_and_phones_keep_only_the_overdue_marker(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../../../../../public/assets/css/components/mobile.css');

        $tablet = $this->mediaBlock($css, '@media (max-width: 1199px)');
        foreach (['.due-date-container', '.date-picker-form-control', '.duedates'] as $selector) {
            $this->assertDoesNotMatchRegularExpression('/\.ticketBox '.preg_quote($selector, '/').'\s*[,{]/', $this->hidingRules($tablet), $selector.' is hidden on tablets');
        }

        $phone = $this->mediaBlock($css, '@media (max-width: 575.98px)');
        foreach (['.due-date-container', '.duedates'] as $selector) {
            $this->assertMatchesRegularExpression('/\.ticketBox '.preg_quote($selector, '/').'\s*[,{]/', $this->hidingRules($phone), $selector.' is shown on phones');
        }
        $this->assertStringContainsString('.ticketBox .due-date-container.is-overdue {', $phone);
    }

    /**
     * The selectors of the rules in $css that set display: none.
     */
    private function hidingRules(string $css): string
    {
        preg_match_all('/([^{}]+)\{[^{}]*display:\s*none[^{}]*\}/', $css, $matches);

        return implode("\n", $matches[1]);
    }

    private function mediaBlock(string $css, string $query): string
    {
        $start = strpos($css, $query);
        $this->assertNotFalse($start, $query.' not found');

        $depth = 0;
        for ($i = strpos($css, '{', $start); $i < strlen($css); $i++) {
            $depth += $css[$i] === '{' ? 1 : ($css[$i] === '}' ? -1 : 0);
            if ($depth === 0) {
                return substr($css, $start, $i - $start + 1);
            }
        }

        return substr($css, $start);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function dueDateBlock(array $values): \DOMElement
    {
        // Render the real to-do row; the timer, status chip and menu are stand-ins.
        $dir = sys_get_temp_dir().'/lt-todoitem-render-'.getmypid();
        if (! is_dir($dir.'/partials') || ! is_dir($dir.'/components')) {
            @mkdir($dir.'/partials', 0777, true);
            @mkdir($dir.'/components', 0777, true);
        }
        file_put_contents($dir.'/partials/timerButton.blade.php', '');
        file_put_contents($dir.'/partials/ticketsubmenu.blade.php', '');
        file_put_contents($dir.'/components/chip-status.blade.php', '');
        app('view')->prependNamespace('tickets', $dir);
        $tpl = new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };
        app('view')->share(['tpl' => $tpl]);

        $ticket = $values + [
            'id' => 125, 'headline' => 'Renew certificates', 'type' => 'task', 'projectId' => 5,
            'projectName' => 'Spring menu launch', 'priority' => 2, 'status' => 3, 'sortIndex' => 10,
            'editFrom' => null, 'children' => [],
        ];

        $html = view('widgets::partials.todoItem', [
            'ticket' => $ticket, 'statusLabels' => [], 'onTheClock' => false, 'tpl' => $tpl,
            'level' => 0, 'groupKey' => 'overdue', 'groupBy' => 'time',
        ])->render();

        $dom = new DOMDocument;
        @$dom->loadHTML($html);
        $blocks = (new DOMXPath($dom))->query('//div[contains(@class, "due-date-container")]');
        $this->assertSame(1, $blocks->length, $html);

        return $blocks->item(0);
    }
}
