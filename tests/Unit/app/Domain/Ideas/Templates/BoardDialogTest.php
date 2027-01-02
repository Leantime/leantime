<?php

namespace Unit\app\Domain\Ideas\Templates;

use Unit\TestCase;

/**
 * The idea board dialog posts either "newCanvas" or "editCanvas", never both: the controller creates
 * a board whenever newCanvas is there, so renaming a board must not send it.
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

    private function render(int|string $boardId, string $title, bool $justCreated = false): string
    {
        $tpl = new class
        {
            public function displayNotification(): string
            {
                return '';
            }
        };

        return view('ideas::boardDialog', ['tpl' => $tpl, 'currentCanvas' => $boardId, 'canvasTitle' => $title, 'justCreated' => $justCreated])->render();
    }

    public function test_a_new_board_is_created(): void
    {
        $html = $this->render('', '');

        $this->assertStringContainsString('action="'.BASE_URL.'/ideas/boardDialog"', $html);
        $this->assertStringContainsString('name="newCanvas"', $html);
        $this->assertStringNotContainsString('name="editCanvas"', $html);
    }

    public function test_an_existing_board_is_renamed_and_not_created_again(): void
    {
        $html = $this->render(4, 'Party "ideas"');

        $this->assertStringContainsString('action="'.BASE_URL.'/ideas/boardDialog/4"', $html);
        $this->assertStringContainsString('name="editCanvas"', $html);
        $this->assertStringNotContainsString('name="newCanvas"', $html);
        $this->assertStringContainsString('value="Party &quot;ideas&quot;"', $html);
    }

    /**
     * Only the answer to creating a board has the mark that ideasController.js looks for.
     */
    public function test_a_new_board_is_marked_as_new(): void
    {
        $this->assertStringContainsString('data-lt-new-idea-board="43"', $this->render(43, 'Spring', true));
        $this->assertStringNotContainsString('data-lt-new-idea-board', $this->render(43, 'Spring'));
        $this->assertStringNotContainsString('data-lt-new-idea-board', $this->render('', ''));
    }

    /**
     * Both pages open the dialog by its address. Their old links had none and did nothing.
     */
    public function test_the_idea_pages_link_to_the_dialog(): void
    {
        foreach (['advancedBoards', 'showBoards'] as $page) {
            $template = file_get_contents(APP_ROOT.'/app/Domain/Ideas/Templates/'.$page.'.blade.php');

            // With the closing quote: the "edit board" link goes on with the board's id.
            $this->assertStringContainsString('<a href="#/ideas/boardDialog">', $template, $page.': board menu');
            $this->assertStringContainsString('link="#/ideas/boardDialog"', $template, $page.': empty page');
        }
    }
}
