<?php

namespace Unit\app\Domain\Notifications\Hxcontrollers;

use Leantime\Core\Exceptions\ValidationException;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Notifications\Hxcontrollers\QuickPlan;
use Leantime\Domain\Notifications\Services\QuickPlan as QuickPlanService;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * The bell's question about tomorrow and the picks in its dialog: changes only on POST, and the
 * list comes back as it is after the change.
 */
final class QuickPlanTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private const PANEL = ['date' => '2026-11-25', 'day' => 'Wed 25', 'planned' => [], 'suggestions' => [], 'projects' => [], 'plannerUrl' => null, 'calendarUrl' => null];

    /** @var array<string, mixed> */
    private array $assigned = [];

    /** @var list<array<int, mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The view factory discovers plugin composer paths, which hits the database unit tests
        // don't have.
        $plugins = $this->createMock(\Leantime\Core\Plugins\Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(\Leantime\Core\Plugins\Plugins::class, $plugins);
    }

    public function test_changes_need_post(): void
    {
        foreach (['add', 'remove', 'addNew', 'close'] as $action) {
            $this->assertSame(405, $this->controller('GET', ['taskId' => '4'])->{$action}()->getStatusCode(), $action);
        }
        $this->assertSame([], $this->calls);
    }

    public function test_each_change_saves_and_shows_the_plan_again(): void
    {
        $this->assertSame('body', $this->controller('POST', ['taskId' => '4'])->add());
        $this->assertSame('body', $this->controller('POST', ['taskId' => '4'])->remove());
        $this->assertSame('body', $this->controller('POST', ['headline' => 'Call the venue', 'projectId' => '3'])->addNew());

        $this->assertSame([['add', 4], ['remove', 4], ['addNew', 'Call the venue', 3]], $this->calls);
        $this->assertSame(self::PANEL, $this->assigned['panel']);
        $this->assertNull($this->assigned['errorMessage']);
    }

    public function test_a_change_that_did_not_save_says_so(): void
    {
        // Not a whole number, so not cast to a to-do that was never picked.
        $this->assertSame('body', $this->controller('POST', ['taskId' => '4abc'])->add());

        $this->assertSame([['add', 0]], $this->calls);
        $this->assertSame('quickplan.not_saved', $this->assigned['errorMessage']);
    }

    public function test_nothing_is_saved_for_a_day_the_page_no_longer_shows_right(): void
    {
        // Opened before midnight, used after it.
        foreach (['add', 'remove', 'addNew', 'close'] as $action) {
            $this->controller('POST', ['taskId' => '4', 'headline' => 'Call the venue', 'projectId' => '3', 'day' => '2026-11-24'])->{$action}();
        }

        $this->assertSame([], $this->calls);
        $this->assertSame('quickplan.new_day', $this->assigned['errorMessage']);
    }

    public function test_a_new_to_do_that_did_not_save_keeps_what_was_typed(): void
    {
        $html = $this->render('body', [
            'panel' => ['projects' => [['id' => 3, 'name' => 'Spring workshop'], ['id' => 4, 'name' => 'Office move']]] + self::PANEL,
            'redrawn' => true,
            'errorMessage' => 'No',
            'typed' => ['headline' => 'Call the "venue"', 'projectId' => 4],
        ]);

        $this->assertStringContainsString('value="Call the &quot;venue&quot;"', $html);
        $this->assertMatchesRegularExpression('/<option value="4"\s+selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="quickPlanNew"[^>]*hidden/', $html, 'the form is open');
    }

    public function test_the_question_leaves_the_bell_once_something_is_planned(): void
    {
        $planned = ['planned' => [['id' => 1, 'title' => 'Site visit', 'why' => '', 'canClear' => true]]] + self::PANEL;

        $this->assertStringContainsString('id="quickPlanBell" hx-swap-oob', $this->render('body', ['panel' => $planned, 'redrawn' => true]));
        $this->assertStringNotContainsString('quickPlanBell" hx-swap-oob', $this->render('body', ['panel' => self::PANEL, 'redrawn' => true]));
        $this->assertStringNotContainsString('quickPlanBell" hx-swap-oob', $this->render('body', ['panel' => $planned]), 'the first page is not an htmx response');
    }

    public function test_the_dialog_links_to_the_planner_or_the_calendar(): void
    {
        $planner = '/href="http:\/\/x\/planner">\s*Open Weekly Planner/';
        $calendar = '/href="http:\/\/x\/calendar\?date=2026-11-25">\s*Open calendar/';

        $html = $this->render('body', ['panel' => ['calendarUrl' => 'http://x/calendar?date=2026-11-25'] + self::PANEL]);
        $this->assertMatchesRegularExpression($calendar, $html);
        $this->assertStringNotContainsString('Open Weekly Planner', $html);

        $html = $this->render('body', ['panel' => ['plannerUrl' => 'http://x/planner'] + self::PANEL]);
        $this->assertMatchesRegularExpression($planner, $html);
        $this->assertStringNotContainsString('Open calendar', $html);

        $html = $this->render('body', ['panel' => self::PANEL]);
        $this->assertStringNotContainsString('<a ', $html, 'no link at all');
    }

    public function test_closing_empties_the_bell_and_closes_the_dialog(): void
    {
        $controller = $this->controller('POST');

        $this->assertSame('bell', $controller->close());
        $this->assertSame([['closeForToday']], $this->calls);
        $this->assertFalse($this->assigned['ask']);
        $this->assertSame(['HX-Trigger' => ['lt:ui:modal.close']], (new \ReflectionProperty(QuickPlan::class, 'headers'))->getValue($controller));
    }

    public function test_the_bell_shows_the_question_only_when_it_is_asked(): void
    {
        $this->assertSame('', trim($this->render('bell', ['ask' => false])));

        $html = $this->render('bell', ['ask' => true, 'date' => '2026-11-25']);
        $this->assertStringContainsString('href="#/notifications/quickPlan"', $html);
        $this->assertStringContainsString('/hx/notifications/quickPlan/close"', $html);
    }

    public function test_the_dialog_escapes_titles_and_only_offers_to_take_off_what_you_can(): void
    {
        $html = $this->render('body', ['panel' => [
            'planned' => [
                ['id' => 1, 'title' => '<b>Draft</b> "it"', 'why' => 'Spring workshop', 'canClear' => true],
                ['id' => 2, 'title' => 'Site visit', 'why' => '10:00 AM', 'canClear' => false],
            ],
            'suggestions' => [['id' => 3, 'title' => 'Print name tags', 'why' => 'Due tomorrow']],
        ] + self::PANEL]);

        $this->assertStringNotContainsString('<b>Draft</b>', $html);
        $this->assertSame(1, substr_count($html, '/quickPlan/remove"'));
        $this->assertStringContainsString('hx-vals="{&quot;taskId&quot;:3}"', $html);
        $this->assertStringNotContainsString('quickPlanNew', $html, 'no project to add to-dos in');
    }

    private function render(string $fragment, array $variables): string
    {
        return view('notifications::partials.quickPlan', $variables)->fragment($fragment);
    }

    private function controller(string $method, array $parameters = []): QuickPlan
    {
        $service = $this->make(QuickPlanService::class, [
            'getPanel' => self::PANEL,
            'isTomorrow' => fn (string $day): bool => $day === '2026-11-25',
            'add' => function (int $taskId): void {
                $this->calls[] = ['add', $taskId];
                if ($taskId === 0) {
                    throw new ValidationException(['taskId' => ["That to-do doesn't exist, or you can't see it."]]);
                }
            },
            'remove' => function (int $taskId): void {
                $this->calls[] = ['remove', $taskId];
            },
            'addNew' => function (string $headline, int $projectId): void {
                $this->calls[] = ['addNew', $headline, $projectId];
            },
            'closeForToday' => function (): void {
                $this->calls[] = ['closeForToday'];
            },
        ]);
        $tpl = $this->make(Template::class, [
            'emptyResponse' => fn ($code = 200): Response => new Response('', $code),
            'assign' => function ($name, $value): void {
                $this->assigned[$name] = $value;
            },
        ]);

        $controller = (new \ReflectionClass(QuickPlan::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => IncomingRequest::create('/hx/notifications/quickPlan/x', $method, $parameters + ['day' => '2026-11-25']), 'tpl' => $tpl, 'language' => $this->make(Language::class, ['__' => fn (string $key): string => $key])] as $property => $value) {
            (new \ReflectionProperty(QuickPlan::class, $property))->setValue($controller, $value);
        }
        $controller->init($service);

        return $controller;
    }
}
