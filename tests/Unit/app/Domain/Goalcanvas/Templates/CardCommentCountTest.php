<?php

namespace Unit\app\Domain\Goalcanvas\Templates;

use PHPUnit\Framework\Attributes\DataProvider;
use Unit\TestCase;

/**
 * Comments on a goal, a to-do and a project update can share an id. The cards counted by id alone, so
 * goal 5 also showed the comments of to-do 5, and each card ran a query of its own. The board already
 * reads the right number with its cards.
 */
final class CardCommentCountTest extends TestCase
{
    /**
     * @dataProvider boards
     */
    #[DataProvider('boards')]
    public function test_a_card_shows_the_number_that_came_with_it(string $template): void
    {
        $source = (string) file_get_contents(APP_ROOT.'/app/Domain/'.$template);

        $this->assertStringContainsString("\$nbcomments = (int) (\$row['commentCount'] ?? 0);", $source);
        $this->assertStringNotContainsString('countComments(', $source);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function boards(): array
    {
        return [
            'goal dashboard' => ['Goalcanvas/Templates/dashboard.blade.php'],
            'goal board' => ['Goalcanvas/Templates/showCanvas.blade.php'],
            'Logic Model' => ['Logicmodelcanvas/Templates/showCanvas.blade.php'],
        ];
    }
}
