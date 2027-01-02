<?php

namespace Unit\app\Domain\Ideas\Tools;

use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Ideas\Services\Ideas;
use Leantime\Domain\Ideas\Tools\CreateIdeaBoardTool;
use Leantime\Domain\Ideas\Tools\CreateIdeaTool;
use Leantime\Domain\Ideas\Tools\EditIdeaTool;
use Leantime\Domain\Ideas\Tools\GetIdeaBoardsTool;
use Leantime\Domain\Ideas\Tools\GetIdeasTool;
use Unit\TestCase;

/**
 * The idea tools wrap the Ideas service's @api methods: they shape the arguments and the answer,
 * and leave permission and validation to the service.
 */
final class IdeaToolsTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /** @var list<array{0: string, 1: array<int, mixed>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        session(['userdata.id' => 5]);
    }

    public function test_boards_and_ideas_are_listed_with_their_ids_and_stages(): void
    {
        $ideas = $this->ideas([
            'getAllBoards' => fn (): array => [['id' => 3, 'title' => 'Party inspiration']],
            'getBoardItems' => fn (): array => [
                ['id' => 41, 'description' => 'Taco bar', 'box' => 'research', 'stage' => 'research', 'stageName' => 'Discovery', 'data' => 'Ask the caterer', 'tags' => 'food', 'milestoneHeadline' => '', 'commentCount' => 2],
                ['id' => 42, 'description' => 'Piñata', 'box' => '0', 'stage' => 'idea', 'data' => '', 'tags' => '', 'milestoneHeadline' => '', 'commentCount' => 0],
            ],
        ]);

        $boards = (string) (new GetIdeaBoardsTool($ideas))->handle(new Request(['projectId' => 9]))->content();
        $list = (string) (new GetIdeasTool($ideas))->handle(new Request(['boardId' => 3]))->content();

        $this->assertMatchesRegularExpression('/id\W+3\b.*?title\W+Party inspiration/si', $boards);
        $this->assertMatchesRegularExpression('/id\W+41\b.*?title\W+Taco bar.*?stage\W+Discovery \(research\)/si', $list, 'the column as the board names it, with its key');
        $this->assertMatchesRegularExpression('/id\W+42\b.*?stage\W+idea\b/si', $list, 'without a name, the key alone');
    }

    public function test_create_board_and_idea_pass_the_given_values(): void
    {
        $ideas = $this->ideas(['createBoard' => fn (): int => 3, 'createIdeaItem' => fn (): int => 41]);

        $board = (string) (new CreateIdeaBoardTool($ideas))->handle(new Request(['projectId' => 9, 'title' => 'Party inspiration']))->content();
        $idea = (string) (new CreateIdeaTool($ideas))->handle(new Request(['boardId' => 3, 'title' => 'Taco bar', 'details' => 'Ask the caterer']))->content();

        $this->assertSame(['createBoard', ['Party inspiration', 9, 5]], $this->calls[0]);
        $this->assertSame(['createIdeaItem', [['canvasId' => 3, 'box' => 'idea', 'description' => 'Taco bar', 'data' => 'Ask the caterer', 'status' => ''], 0, 5]], $this->calls[1]);
        $this->assertStringContainsString('ID: 3', $board);
        $this->assertStringContainsString('ID: 41', $idea);
    }

    public function test_edit_sends_only_the_fields_given_and_reports_the_services_refusal(): void
    {
        $ideas = $this->ideas(['patchIdeaItem' => fn ($id, $params) => isset($params['box']) && $params['box'] === 'someday'
            ? throw new ValidationException(['box' => ['Unknown idea stage.']], 'Unknown idea stage.')
            : true]);

        $moved = (new EditIdeaTool($ideas))->handle(new Request(['id' => 41, 'stage' => 'prototype']));
        $refused = (new EditIdeaTool($ideas))->handle(new Request(['id' => 41, 'stage' => 'someday']));
        $nothing = (new EditIdeaTool($ideas))->handle(new Request(['id' => 41]));

        $this->assertSame(['patchIdeaItem', [41, ['box' => 'prototype']]], $this->calls[0]);
        $this->assertFalse($moved->isError());
        $this->assertTrue($refused->isError());
        $this->assertStringContainsString('Unknown idea stage', (string) $refused->content());
        $this->assertTrue($nothing->isError());
        $this->assertCount(2, $this->calls);
    }

    /**
     * @param  array<string, \Closure>  $methods
     */
    private function ideas(array $methods): Ideas
    {
        $recording = [];
        foreach ($methods as $name => $result) {
            $recording[$name] = function (...$args) use ($name, $result) {
                $this->calls[] = [$name, $args];

                return $result(...$args);
            };
        }

        return $this->make(Ideas::class, $recording);
    }
}
