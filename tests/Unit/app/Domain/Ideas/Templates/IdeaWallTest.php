<?php

namespace Unit\app\Domain\Ideas\Templates;

use Unit\TestCase;

/**
 * The ideas on the wall get their place while the page arrives. For that, the script has to stand
 * before the first idea: after the last one, the ideas first show up in one long column and then jump.
 */
final class IdeaWallTest extends TestCase
{
    public function test_ideas_get_their_place_from_the_first_one_on(): void
    {
        $template = file_get_contents(APP_ROOT.'/app/Domain/Ideas/Templates/showBoards.blade.php');

        $wall = strpos($template, 'id="ideaMason"');
        $script = strpos($template, 'leantime.ideasController.placeIdeasAsTheyArrive(');
        $firstIdea = strpos($template, '@foreach ($canvasItems as $row)');

        $this->assertNotFalse($wall);
        $this->assertNotFalse($script);
        $this->assertGreaterThan($wall, $script);
        $this->assertLessThan($firstIdea, $script);
    }

    public function test_the_script_has_what_the_page_calls(): void
    {
        $script = file_get_contents(APP_ROOT.'/app/Domain/Ideas/Js/ideasController.js');

        $this->assertStringContainsString('placeIdeasAsTheyArrive:placeIdeasAsTheyArrive', $script);
    }
}
