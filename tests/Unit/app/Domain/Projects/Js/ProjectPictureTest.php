<?php

namespace Unit\app\Domain\Projects\Js;

use Unit\TestCase;

/**
 * projectsController.readURL() shows a picked project picture in a crop box (Croppie). Croppie
 * can't be set up twice on one element, so the box of the last picture has to go first.
 *
 * Runs the real controller in Node with stubs that behave like Croppie. Skipped when Node isn't
 * installed.
 */
final class ProjectPictureTest extends TestCase
{
    private const SHIM = <<<'JS'
        const boxes = {};
        global.document = { addEventListener: () => {} };
        global.window = global;
        global.leantime = {};
        global.FileReader = class {
            readAsDataURL(file) { this.onload({ currentTarget: { result: file } }); }
        };
        global.jQuery = (selector) => {
            const element = {
                hide: () => element,
                show: () => element,
                ready: () => element,
                croppie: (options, args) => {
                    if (options === 'destroy') {
                        delete boxes[selector];
                    } else if (options === 'bind') {
                        boxes[selector] = args.url;
                    } else if (selector in boxes) {
                        throw new Error("Croppie: Can't initialize croppie more than once");
                    } else {
                        boxes[selector] = null;
                    }
                    return element;
                },
            };
            return element;
        };
        require(process.argv[1]);
        leantime.projectsController.readURL({ files: ['first.png'] });
        leantime.projectsController.readURL({ files: ['second.png'] });
        const shown = Object.values(boxes);
        leantime.projectsController.clearCroppie();
        process.stdout.write(JSON.stringify({ shown, afterRemove: Object.values(boxes) }));
        JS;

    public function test_a_second_picture_replaces_the_first_and_remove_clears_it(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        $controller = realpath(__DIR__.'/../../../../../../app/Domain/Projects/Js/projectsController.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($controller).' 2>&1');

        $this->assertSame(['shown' => ['second.png'], 'afterRemove' => []], json_decode($output, true), $output);
    }
}
