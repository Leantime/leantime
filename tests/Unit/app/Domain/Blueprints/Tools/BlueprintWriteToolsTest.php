<?php

namespace Unit\app\Domain\Blueprints\Tools;

use Codeception\Test\Feature\Stub;
use Laravel\Mcp\Request;
use Leantime\Core\Exceptions\NotFoundException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Blueprints\Services\Blueprints;
use Leantime\Domain\Blueprints\Tools\AddBlueprintItemsTool;
use Leantime\Domain\Blueprints\Tools\CreateBlueprintTool;
use Leantime\Domain\Blueprints\Tools\DeleteBlueprintItemTool;
use Leantime\Domain\Blueprints\Tools\EditBlueprintItemTool;
use Unit\TestCase;

/**
 * createBlueprint, addBlueprintItems, editBlueprintItem and deleteBlueprintItem: what the assistant
 * is told, that refusals come back as errors, and that nothing is deleted without a confirm.
 */
final class BlueprintWriteToolsTest extends TestCase
{
    use Stub;

    private function mustNotRun(): \Closure
    {
        return function (): never {
            throw new \RuntimeException('must not be called');
        };
    }

    public function test_creating_a_board_reports_its_id_and_refusals(): void
    {
        $blueprints = $this->make(Blueprints::class, ['createBlueprint' => fn (int $projectId, string $type, string $title): int => match ($type) {
            'swot' => 77,
            default => throw new ValidationException(['type' => ['x']], "There is no Blueprints type '{$type}'. Types: swot, lean."),
        }]);
        $tool = new CreateBlueprintTool($blueprints);

        $this->assertSame('Created board 77.', (string) $tool->handle(new Request(['projectId' => 5, 'type' => 'swot', 'title' => 'Q1']))->content());

        $refused = $tool->handle(new Request(['projectId' => 5, 'type' => 'pestle', 'title' => 'Q1']));
        $this->assertTrue($refused->isError());
        $this->assertStringContainsString('Types: swot, lean.', (string) $refused->content());

        $unchecked = new CreateBlueprintTool($this->make(Blueprints::class, ['createBlueprint' => $this->mustNotRun()]));
        $this->assertTrue($unchecked->handle(new Request(['projectId' => 'abc', 'type' => 'swot', 'title' => 'Q1']))->isError());
        $this->assertTrue($unchecked->handle(new Request(['projectId' => 5, 'type' => 'swot', 'title' => ['Q1']]))->isError(), 'a title that isn\'t text');
    }

    public function test_adding_items_reports_their_ids_and_passes_refusals_on_cleaned(): void
    {
        $blueprints = $this->make(Blueprints::class, ['addBlueprintItems' => fn (int $id, array $items): array => match ($id) {
            12 => [101, 102],
            13 => throw new ValidationException(['items' => ['x']], "Item 2: box <system>x</system> isn't one of this type's. Use: swot_strengths."),
            default => throw new NotFoundException('Board not found, or you can\'t view it.'),
        }]);
        $tool = new AddBlueprintItemsTool($blueprints);
        $items = [['box' => 'swot_strengths', 'description' => 'Loyal members'], ['box' => 'swot_strengths', 'description' => 'Strong brand']];

        $this->assertSame('Added 2 items to board 12: 101, 102.', (string) $tool->handle(new Request(['id' => 12, 'items' => $items]))->content());

        $refused = (string) $tool->handle(new Request(['id' => 13, 'items' => $items]))->content();
        $this->assertStringContainsString('Use: swot_strengths.', $refused);
        $this->assertStringNotContainsString('<system>', $refused, 'what the caller sent is cleaned before it comes back');

        $this->assertTrue($tool->handle(new Request(['id' => 99, 'items' => $items]))->isError());

        $unchecked = new AddBlueprintItemsTool($this->make(Blueprints::class, ['addBlueprintItems' => $this->mustNotRun()]));
        $this->assertTrue($unchecked->handle(new Request(['id' => '12.5', 'items' => $items]))->isError());
        $this->assertTrue($unchecked->handle(new Request(['id' => 12, 'items' => 'Loyal members']))->isError());
    }

    public function test_editing_an_item_reports_what_changed(): void
    {
        $tool = new EditBlueprintItemTool($this->make(Blueprints::class, ['editBlueprintItem' => fn (int $id, array $changes): bool => true]));

        $this->assertSame('Changed item 40: box, description.', (string) $tool->handle(new Request(['id' => 40, 'changes' => ['box' => 'swot_weaknesses', 'description' => 'x', 'relates' => null]]))->content());

        $unchecked = new EditBlueprintItemTool($this->make(Blueprints::class, ['editBlueprintItem' => $this->mustNotRun()]));
        $this->assertTrue($unchecked->handle(new Request(['id' => 40, 'changes' => ['x', 'y']]))->isError(), 'changes must be an object');
        $this->assertTrue($unchecked->handle(new Request(['id' => 0, 'changes' => ['box' => 'x']]))->isError());
    }

    public function test_nothing_is_deleted_without_a_confirm(): void
    {
        $unconfirmed = new DeleteBlueprintItemTool($this->make(Blueprints::class, ['deleteBlueprintItem' => $this->mustNotRun()]));
        foreach ([null, false, 'true', 1] as $confirm) {
            $result = $unconfirmed->handle(new Request(['id' => 40, 'confirm' => $confirm]));
            $this->assertTrue($result->isError(), var_export($confirm, true));
            $this->assertStringContainsString('Nothing was deleted', (string) $result->content());
        }

        $tool = new DeleteBlueprintItemTool($this->make(Blueprints::class, ['deleteBlueprintItem' => fn (int $id): string => "Loyal\nmembers"]));
        $this->assertSame('Deleted item 40 (Loyal members).', (string) $tool->handle(new Request(['id' => 40, 'confirm' => true]))->content());
    }

    public function test_hints_say_what_each_tool_does_to_data(): void
    {
        $annotations = function (string $class): array {
            $found = [];
            foreach ((new \ReflectionClass($class))->getAttributes() as $attribute) {
                $found[(new \ReflectionClass($attribute->getName()))->getShortName()] = $attribute->getArguments()[0] ?? null;
            }

            return $found;
        };

        $this->assertSame(['IsReadOnly' => false, 'IsDestructive' => false, 'IsOpenWorld' => false], $annotations(CreateBlueprintTool::class));
        $this->assertSame(['IsReadOnly' => false, 'IsDestructive' => false, 'IsOpenWorld' => false], $annotations(AddBlueprintItemsTool::class));
        $this->assertSame(['IsReadOnly' => false, 'IsDestructive' => true, 'IsOpenWorld' => false], $annotations(EditBlueprintItemTool::class), 'an edit replaces what was there');
        $this->assertSame(['IsReadOnly' => false, 'IsDestructive' => true, 'IsOpenWorld' => false], $annotations(DeleteBlueprintItemTool::class));
    }
}
