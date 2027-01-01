<?php

namespace Unit\app\Core\UI;

use Leantime\Core\Plugins\Plugins;
use Unit\TestCase;

/**
 * Blade's {{ }} encodes what it prints. With $tpl->escape() inside, a name was encoded twice and
 * "Smith & Sons" was shown as "Smith &amp; Sons".
 */
final class NamesEncodedOnceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }
        // The view factory looks up plugin paths, which need the database.
        app()->instance(Plugins::class, $this->createConfiguredMock(Plugins::class, ['getEnabledPluginPaths' => []]));
    }

    /**
     * @dataProvider templates
     */
    public function test_a_name_is_encoded_once(string $template): void
    {
        $source = file_get_contents(APP_ROOT.'/app/Domain/'.$template.'.blade.php');

        // Text between tags, and the note of a time entry. Ids in addresses are not names.
        $this->assertDoesNotMatchRegularExpression('/(>|\(|content="|^\s*)\{\{ \$tpl->escape\(/m', $source);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function templates(): array
    {
        $templates = [
            'Api/Templates/apiKey', 'Api/Templates/newAPIKey', 'Blueprints/Templates/showBoards',
            'Ideas/Templates/advancedBoards', 'Ideas/Templates/ideaDialog', 'Ideas/Templates/showBoards',
            'Logicmodelcanvas/Templates/showCanvas', 'Reports/Templates/partials/changedThisPeriod',
            'Reports/Templates/partials/goalTable', 'Reports/Templates/partials/milestoneList',
            'Reports/Templates/partials/statusNarrative', 'Reports/Templates/show',
            'Sprints/Templates/sprintdialog', 'Tickets/Templates/partials/kanbanCards',
            'Tickets/Templates/partials/quickadd-form', 'Tickets/Templates/showAll', 'Tickets/Templates/showList',
            'Tickets/Templates/submodules/subTasks', 'Tickets/Templates/submodules/ticketFilter',
            'Tickets/Templates/submodules/ticketHeader', 'Tickets/Templates/submodules/timelineHeader',
            'Timesheets/Templates/showMy', 'Wiki/Templates/articleDialog', 'Wiki/Templates/wikiDialog',
        ];

        return array_combine($templates, array_map(fn (string $template): array => [$template], $templates));
    }

    public function test_a_milestone_in_a_report_shows_its_name_as_typed(): void
    {
        $milestone = (object) ['headline' => 'Baseline "A" & <b>', 'projectName' => "O'Neill & Sons"];

        $html = view('reports::partials.changedThisPeriod', [
            'slippage' => ['pushedOut' => [], 'addedMidPeriod' => [$milestone]],
            'showProjects' => true,
        ])->render();

        $this->assertStringContainsString('Baseline &quot;A&quot; &amp; &lt;b&gt;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }
}
