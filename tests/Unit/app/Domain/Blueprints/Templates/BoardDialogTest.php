<?php

namespace Unit\app\Domain\Blueprints\Templates;

use Unit\TestCase;

/**
 * The board dialog posts "editCanvas" with the board's id for a board that exists, and "newCanvas"
 * only without one: the controller creates a board whenever newCanvas is there.
 */
final class BoardDialogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
    }

    private function render(int|string $boardId, string $title): string
    {
        $tpl = new class
        {
            public function displayNotification(): string
            {
                return '<p>Board name already exists</p>';
            }
        };

        return view('blueprints::boardDialog', ['tpl' => $tpl, 'canvasSlug' => 'swot', 'currentCanvas' => $boardId, 'canvasTitle' => $title])->render();
    }

    public function test_a_new_board_is_created(): void
    {
        $html = $this->render('', '');

        $this->assertStringContainsString('action="'.BASE_URL.'/blueprints/swot/boardDialog"', $html);
        $this->assertStringContainsString('name="newCanvas"', $html);
        $this->assertStringNotContainsString('name="editCanvas"', $html);
    }

    public function test_an_existing_board_is_saved_not_created(): void
    {
        $html = $this->render(42, 'Spring');

        $this->assertStringContainsString('action="'.BASE_URL.'/blueprints/swot/boardDialog/42"', $html);
        $this->assertStringContainsString('name="editCanvas" value="42"', $html);
        $this->assertStringNotContainsString('name="newCanvas"', $html);
    }

    public function test_the_dialog_shows_the_message_of_a_save(): void
    {
        $this->assertStringContainsString('<p>Board name already exists</p>', $this->render(42, 'Spring'));
    }
}
