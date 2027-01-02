<?php

declare(strict_types=1);

namespace Unit\app\Domain\Projects\Templates;

use Unit\TestCase;

/**
 * The star of a project card. PostgreSQL reads "is it a favorite" as true or false and MySQL as 1 or
 * 0. What the star sends has to be valid JSON with both, or the click fails.
 */
final class ProjectCardStarTest extends TestCase
{
    /**
     * @dataProvider values
     */
    public function test_the_star_sends_valid_json(bool|int $isFavorite, int $sent): void
    {
        $card = (string) file_get_contents(dirname(__DIR__, 6).'/app/Domain/Projects/Templates/partials/projectCard.blade.php');
        $this->assertSame(1, preg_match("/hx-vals='(\{\"isFavorite\".*?\})'\s/", $card, $match));

        $json = \Illuminate\Support\Facades\Blade::render($match[1], ['project' => ['id' => 5, 'isFavorite' => $isFavorite], 'type' => 'simple']);

        $this->assertSame(['isFavorite' => $sent, 'projectId' => 5, 'type' => 'simple'], json_decode($json, true));
    }

    /**
     * @return array<string, array{bool|int, int}>
     */
    public static function values(): array
    {
        return ['PostgreSQL, no' => [false, 0], 'PostgreSQL, yes' => [true, 1], 'MySQL, no' => [0, 0], 'MySQL, yes' => [1, 1]];
    }
}
