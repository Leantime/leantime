<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use Codeception\Test\Unit;

/**
 * One closing div too many on the goals overview ended the page's row early: the left menu scrolled
 * away with the page and everything after the content landed below it.
 */
final class DashboardMarkupTest extends Unit
{
    public function test_the_goals_overview_closes_exactly_the_divs_it_opens(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 6).'/app/Domain/Goalcanvas/Templates/dashboard.blade.php');
        $markup = (string) preg_replace('/\{\{--.*?--\}\}|<script\b.*?<\/script>/s', '', $template);

        $this->assertGreaterThan(0, preg_match_all('/<div\b/', $markup));
        $this->assertSame(preg_match_all('/<div\b/', $markup), preg_match_all('/<\/div>/', $markup));
    }
}
