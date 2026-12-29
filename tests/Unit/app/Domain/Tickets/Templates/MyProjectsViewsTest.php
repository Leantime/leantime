<?php

namespace Unit\app\Domain\Tickets\Templates;

use Unit\TestCase;

/**
 * My Projects has three views: Card, Timeline and Table. Card had no way to the other two, and the
 * Client filter of the Timeline sent a name the page doesn't read, so every client showed everything.
 */
final class MyProjectsViewsTest extends TestCase
{
    private function source(string $path): string
    {
        return (string) file_get_contents(APP_ROOT.'/app/Domain/'.$path);
    }

    public function test_all_three_views_show_the_same_tabs(): void
    {
        foreach (['Projects/Templates/projectHub', 'Tickets/Templates/roadmapAll', 'Tickets/Templates/showAllMilestonesOverview'] as $view) {
            $this->assertStringContainsString('<x-tickets::portfolio-tabs', $this->source($view.'.blade.php'), $view);
        }
    }

    public function test_the_timelines_client_filter_sends_what_the_page_reads(): void
    {
        $this->assertStringContainsString("\$_GET['client']", $this->source('Tickets/Controllers/RoadmapAll.php'));

        preg_match_all('/tickets\/roadmapAll\?(\w+)=/', $this->source('Tickets/Templates/roadmapAll.blade.php'), $names);
        $this->assertSame(['client'], $names[1]);
    }
}
