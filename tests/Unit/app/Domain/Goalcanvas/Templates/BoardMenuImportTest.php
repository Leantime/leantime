<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use Leantime\Domain\Goalcanvas\Controllers\Dashboard;
use Leantime\Domain\Goalcanvas\Controllers\ShowCanvas;
use Unit\TestCase;

/**
 * Goals come in through the Integrations page. The goal board's menu doesn't offer its own import:
 * that one had no dialog, and the board import can't read goal boards.
 */
final class BoardMenuImportTest extends TestCase
{
    public function test_the_goal_board_menu_offers_no_import(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Goalcanvas/Templates/showCanvas.blade.php');

        $this->assertStringContainsString('links.icon.export', $template);
        $this->assertStringNotContainsString('links.icon.import', $template);
    }

    public function test_the_goal_pages_take_no_board_file(): void
    {
        foreach ([ShowCanvas::class, Dashboard::class] as $controller) {
            $source = (string) file_get_contents((string) (new \ReflectionClass($controller))->getFileName());

            $this->assertStringNotContainsString('canvasfile', $source, $controller);
        }
    }
}
