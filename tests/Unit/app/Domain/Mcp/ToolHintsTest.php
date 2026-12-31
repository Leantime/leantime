<?php

namespace Unit\app\Domain\Mcp;

use Laravel\Mcp\Server\Tool;
use ReflectionClass;
use Unit\TestCase;

/**
 * Every MCP tool in app/Domain/{Domain}/Tools sets readOnlyHint, destructiveHint and openWorldHint
 * explicitly, as the Claude and ChatGPT directory reviews require.
 *
 * - destructiveHint: true when the tool can change or remove existing data; adding is not destructive.
 * - openWorldHint: true when data leaves the workspace.
 */
final class ToolHintsTest extends TestCase
{
    private const REQUIRED = ['readOnlyHint', 'destructiveHint', 'openWorldHint'];

    public function test_every_tool_sets_all_three_hints(): void
    {
        $tools = $this->toolClasses();
        $this->assertNotEmpty($tools);

        $missing = [];
        foreach ($tools as $class) {
            $hints = (new ReflectionClass($class))->newInstanceWithoutConstructor()->annotations();
            foreach (self::REQUIRED as $hint) {
                if (! is_bool($hints[$hint] ?? null)) {
                    $missing[] = "{$class}: {$hint}";
                }
            }
        }

        $this->assertSame([], $missing, 'Tools missing an explicit hint');
    }

    public function test_read_only_tools_are_not_destructive(): void
    {
        $wrong = [];
        foreach ($this->toolClasses() as $class) {
            $hints = (new ReflectionClass($class))->newInstanceWithoutConstructor()->annotations();
            if (($hints['readOnlyHint'] ?? false) === true && ($hints['destructiveHint'] ?? false) === true) {
                $wrong[] = $class;
            }
        }

        $this->assertSame([], $wrong, 'Read-only tools marked destructive');
    }

    /**
     * @return list<class-string<Tool>>
     */
    private function toolClasses(): array
    {
        $classes = [];
        foreach (glob(dirname(__DIR__, 5).'/app/Domain/*/Tools/*Tool.php') ?: [] as $file) {
            $domain = basename(dirname($file, 2));
            $class = 'Leantime\\Domain\\'.$domain.'\\Tools\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Tool::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
