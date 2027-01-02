<?php

declare(strict_types=1);

namespace Unit\app\Domain\Projects\Templates;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * The progress on a project card is a whole percent. "42.86% Complete" wrapped onto a second line in
 * a narrow card and made the card grow after the page was up.
 */
final class ProjectProgressPercentTest extends TestCase
{
    public function test_the_progress_is_a_whole_percent(): void
    {
        // The view factory looks plugins up in the database, which unit tests do not have.
        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $html = view('projects::partials.projectCardProgressBar', [
            'project' => ['progress' => ['percent' => 42.857], 'status' => '', 'team' => []],
        ])->render();

        $this->assertStringContainsString('43% Complete', $html);
        $this->assertStringNotContainsString('42.8', $html);
    }
}
