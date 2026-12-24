<?php

namespace Unit\app\Core\UI;

use Leantime\Core\UI\AssetVersion;
use Unit\TestCase;

final class AssetVersionTest extends TestCase
{
    public function test_a_new_build_of_the_same_file_gets_a_new_number(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lt-asset-');

        touch($file, 1000);
        clearstatcache();
        $this->assertSame('1000', AssetVersion::of($file, '3.18.0'));

        touch($file, 2000);
        clearstatcache();
        $this->assertSame('2000', AssetVersion::of($file, '3.18.0'));

        unlink($file);
    }

    public function test_a_missing_file_falls_back_to_the_app_version(): void
    {
        $this->assertSame('3.18.0', AssetVersion::of('/no/such/file.js', '3.18.0'));
        $this->assertStringEndsWith('/dist/js/no-such-file.js?v=3.18.0', AssetVersion::distUrl('js/no-such-file.js', '3.18.0'));
    }

    public function test_the_files_a_page_switches_between_share_the_newest_time(): void
    {
        $folder = sys_get_temp_dir().'/lt-theme-'.bin2hex(random_bytes(6));
        foreach (['default/light.css' => 1000, 'default/dark.css' => 2000, 'minimal/light.css' => 3000, 'minimal/theme.js' => 4000] as $file => $time) {
            is_dir(dirname($folder.'/'.$file)) || mkdir(dirname($folder.'/'.$file), 0777, true);
            touch($folder.'/'.$file, $time);
        }
        clearstatcache();

        $this->assertSame('3000', AssetVersion::ofNewest($folder.'/*/*.css', '3.18.0'));

        array_map(unlink(...), glob($folder.'/*/*'));
        array_map(rmdir(...), glob($folder.'/*'));
        rmdir($folder);

        $this->assertSame('3.18.0', AssetVersion::ofNewest($folder.'/*/*.css', '3.18.0'));
    }

    /**
     * Every built script and style in the page's frame goes through distUrl(). A plain address would
     * give people an old file after an update that keeps the version number.
     */
    public function test_the_page_frame_loads_built_files_with_their_build_time(): void
    {
        foreach (['header', 'pageBottom'] as $section) {
            $template = file_get_contents(APP_ROOT.'/app/Views/Templates/sections/'.$section.'.blade.php');

            $this->assertStringContainsString('AssetVersion::distUrl(', $template);
            $this->assertDoesNotMatchRegularExpression('#dist/(js/compiled-|css/)#', $template, $section);
        }
    }
}
