<?php

namespace Unit\app\Domain\Dashboard\Services;

use Leantime\Domain\Dashboard\Services\ProjectStart;
use PHPUnit\Framework\TestCase;

class ProjectStartTest extends TestCase
{
    public function test_a_new_project_shows_three_steps_with_none_done(): void
    {
        $steps = ProjectStart::steps(7, 0, 0, 1);

        $this->assertSame(['todo', 'update', 'invite'], array_column($steps, 'key'));
        $this->assertSame([false, false, false], array_column($steps, 'done'));
        $this->assertSame('todo', ProjectStart::next($steps));
        $this->assertSame('#/users/newUser?preSelectProjectId=7', $steps[2]['href']);
    }

    public function test_steps_tick_themselves_from_what_the_project_has(): void
    {
        $steps = ProjectStart::steps(7, 3, 0, 2);

        $this->assertSame([true, false, true], array_column($steps, 'done'));
        $this->assertSame('update', ProjectStart::next($steps));
    }

    public function test_the_list_goes_away_when_all_three_are_done(): void
    {
        $this->assertNull(ProjectStart::steps(7, 1, 1, 2));
        $this->assertNull(ProjectStart::next(null));
    }
}
