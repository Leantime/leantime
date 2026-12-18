<?php

namespace Unit\app\Domain\Dashboard\Services;

use Leantime\Domain\Dashboard\Services\ProjectStart;
use PHPUnit\Framework\TestCase;

class ProjectStartTest extends TestCase
{
    protected function setUp(): void
    {
        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
    }

    public function test_a_new_project_shows_goal_milestone_todo_in_that_order(): void
    {
        $steps = ProjectStart::steps(0, 0, 0);

        $this->assertSame(['goal', 'milestone', 'todo'], array_column($steps, 'key'));
        $this->assertSame([false, false, false], array_column($steps, 'done'));
        $this->assertSame('goal', ProjectStart::next($steps));
    }

    public function test_steps_tick_themselves_from_what_the_project_has(): void
    {
        $steps = ProjectStart::steps(0, 2, 5);

        $this->assertSame([false, true, true], array_column($steps, 'done'));
        $this->assertSame('goal', ProjectStart::next($steps));
    }

    public function test_the_list_goes_away_when_all_three_are_done(): void
    {
        $this->assertNull(ProjectStart::steps(1, 1, 1));
        $this->assertNull(ProjectStart::next(null));
    }

    public function test_a_finished_old_project_checklist_keeps_the_list_away(): void
    {
        $this->assertTrue(ProjectStart::oldChecklistFinished(100));
        $this->assertFalse(ProjectStart::oldChecklistFinished(87.5), 'partly done');
        $this->assertFalse(ProjectStart::oldChecklistFinished(null), 'no checklist read');
    }
}
