<?php

namespace Unit\app\Views\Components;

use Illuminate\Support\Facades\Blade;
use Unit\TestCase;

/**
 * Blade prints a component tag it can't read as plain text: the control is missing from the page, and a
 * closing tag without its opening one is a 500. It happens when an attribute holds its own kind of quote:
 *
 *     hx-vals='{"id": {{ $row['id'] }}}'                    not read as a component
 *     hx-vals="{{ json_encode(['id' => $row['id']]) }}"     read
 */
final class ComponentTagsCompileTest extends TestCase
{
    public function test_every_component_tag_compiles(): void
    {
        $root = dirname(__DIR__, 5);
        $unread = [];
        $templates = 0;

        foreach (['app/Domain', 'app/Views'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }
                $templates++;

                if (preg_match_all('/<\/?x-[\w:.-]+/', Blade::compileString((string) file_get_contents($file->getPathname())), $tags)) {
                    $unread[] = substr($file->getPathname(), strlen($root) + 1).': '.implode(', ', array_unique($tags[0]));
                }
            }
        }

        $this->assertGreaterThan(200, $templates, 'The templates were not found.');
        $this->assertSame([], $unread, "Blade can't read these component tags (look for nested quotes):");
    }
}
