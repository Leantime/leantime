<?php

namespace Unit\app\Domain\Errors;

use Symfony\Component\Finder\Finder;
use Unit\TestCase;

/** Every error page a controller, service or handler names has a template. */
final class ErrorPagesExistTest extends TestCase
{
    public function test_every_error_page_the_app_names_has_a_template(): void
    {
        $missing = [];
        $files = Finder::create()->files()->name('*.php')->in(APP_ROOT.'/app/Domain')->in(APP_ROOT.'/app/Core');

        foreach ($files as $file) {
            preg_match_all("/'errors\.(error\d{3})'/", $file->getContents(), $matches);
            foreach (array_unique($matches[1]) as $page) {
                if (! is_file(APP_ROOT.'/app/Domain/Errors/Templates/'.$page.'.blade.php')) {
                    $missing[] = $page.' in '.$file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
