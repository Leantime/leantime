<?php

namespace Unit\app\Domain\Help\Services;

use Leantime\Core\Events\EventDispatcher;
use Leantime\Core\UI\UiState;
use Leantime\Domain\Help\Services\HelpGuide;
use Unit\TestCase;

/**
 * "Seen" is only saved for pages that core or a plugin declares.
 */
final class HelpGuideSeenPagesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $dispatcherSnapshot = [];

    /** @var array<string, string> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach (['filterRegistry', 'available_hooks', 'patternMatchCache', 'compiledPatternCache', 'filterRegistryVersion'] as $prop) {
            $this->dispatcherSnapshot[$prop] = $reflection->getProperty($prop)->getValue();
        }
        session(['userdata.id' => 7]);
    }

    protected function tearDown(): void
    {
        $reflection = new \ReflectionClass(EventDispatcher::class);
        foreach ($this->dispatcherSnapshot as $prop => $value) {
            $reflection->getProperty($prop)->setValue(null, $value);
        }

        parent::tearDown();
    }

    private function guide(): HelpGuide
    {
        $ui = $this->createMock(UiState::class);
        $ui->method('set')->willReturnCallback(function (string $name, string $value): void {
            $this->saved[$name] = $value;
        });

        return new HelpGuide($ui);
    }

    public function test_only_declared_pages_are_saved(): void
    {
        $this->assertTrue($this->guide()->markSeen('todos'));
        $this->assertTrue($this->guide()->markSeen('My-Work'), 'in any case');

        foreach (['', 'anything', 'todos2', 'todos,goals', str_repeat('a', 300)] as $unknown) {
            $this->assertFalse($this->guide()->markSeen($unknown), $unknown);
        }

        $this->assertSame([HelpGuide::STATE_SEEN.'todos' => '1', HelpGuide::STATE_SEEN.'my-work' => '1'], $this->saved);
    }

    public function test_a_plugin_page_counts_also_when_it_is_only_added_on_its_own_route(): void
    {
        EventDispatcher::add_filter_listener(HelpGuide::HOOK_CONTEXT.'.pages', function (array $pages, array $params): array {
            if ($params['route'] === 'myweek.show' && $params['userId'] === 7) {
                $pages['WeeklyPlanner'] = ['key' => 'WeeklyPlanner', 'routes' => ['myweek.show'], 'title' => 'Weekly Planner', 'items' => []];
            }

            return $pages;
        });

        $this->assertFalse($this->guide()->markSeen('WeeklyPlanner'));
        $this->assertTrue($this->guide()->markSeen('WeeklyPlanner', 'myweek.show'));
        $this->assertSame([HelpGuide::STATE_SEEN.'weeklyplanner' => '1'], $this->saved);
    }
}
