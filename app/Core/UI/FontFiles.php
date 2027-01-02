<?php

namespace Leantime\Core\UI;

use Illuminate\Support\Facades\Cache;

/**
 * The font files nearly every page needs: the person's text font and the icons.
 *
 * A browser only asks for a font once it draws text in it. Until the file is there, icons and words
 * have another width, so lines wrap differently and the page moves when it arrives. The page's head
 * names these files, so they load together with the styles.
 */
final class FontFiles
{
    private const ICONS = 'Font Awesome 6 Free';

    /**
     * The addresses to load first. They have to be the same as in the styles, including the part
     * after the "?", or the browser loads each file twice; so they are read from the built styles.
     *
     * @param  string  $version  The app version, which is part of the style file's name.
     * @param  string  $font  Name of the text font, for example "Roboto".
     * @return list<string> Empty when the styles aren't built.
     */
    public static function urls(string $version, string $font): array
    {
        $file = APP_ROOT.'/public/dist/css/main.'.$version.'.min.css';
        $builtAt = AssetVersion::of($file, '');
        if ($builtAt === '') {
            return [];
        }

        $paths = Cache::store('installation')->remember(
            'fontFiles.'.$builtAt.'.'.md5($font),
            now()->addMonth(),
            fn (): array => self::paths((string) file_get_contents($file), $font)
        );

        return array_map(fn (string $path): string => BASE_URL.'/dist/'.$path, $paths);
    }

    /**
     * The upright files of the text font and the icons, as paths inside public/dist.
     *
     * @return list<string>
     */
    public static function paths(string $css, string $font): array
    {
        preg_match_all('/@font-face\s*\{([^}]*)\}/', $css, $faces);

        $paths = [];
        foreach ([$font, self::ICONS] as $family) {
            foreach ($faces[1] as $face) {
                $isFamily = preg_match('/font-family:\s*([^;]+)/', $face, $name) === 1
                    && strcasecmp(trim(stripslashes($name[1]), " \"'"), $family) === 0;
                $isItalic = preg_match('/font-style:\s*italic/', $face) === 1;

                // The first address of a face is the one browsers take.
                if ($isFamily && ! $isItalic && preg_match('#url\(["\']?\.\./(fonts/[^"\')]+)#', $face, $url) === 1) {
                    $paths[] = $url[1];
                }
            }
        }

        return array_values(array_unique($paths));
    }
}
