<?php

namespace Leantime\Core\UI;

/**
 * The number behind "?v=" on Leantime's own scripts and styles.
 *
 * The file names only change with the app version, and servers let browsers keep these files for a
 * long time. A new build of the same version would then give people new pages with old scripts. The
 * time the file was built changes with every build, so the browser gets the new one exactly then.
 */
final class AssetVersion
{
    /**
     * The "?v=" value for a file.
     *
     * @param  string  $file  Full path on disk.
     * @param  string  $fallback  Used when the file isn't there, normally the app version.
     */
    public static function of(string $file, string $fallback): string
    {
        $builtAt = is_file($file) ? filemtime($file) : false;

        return $builtAt === false ? $fallback : (string) $builtAt;
    }

    /**
     * One "?v=" value for a whole set of files: the time of the newest one.
     *
     * For files whose address the page may change to another one of the set and keep the "?v=", as
     * the light and dark switch does with the theme's styles.
     *
     * @param  string  $pattern  glob() pattern, for example "/path/theme/{name}/css/*.css".
     * @param  string  $fallback  Used when there is no such file, normally the app version.
     */
    public static function ofNewest(string $pattern, string $fallback): string
    {
        $times = array_filter(array_map(filemtime(...), glob($pattern) ?: []));

        return $times === [] ? $fallback : (string) max($times);
    }

    /**
     * The address of a built file in public/dist.
     *
     * @param  string  $path  Inside dist, for example "js/compiled-app.3.18.0.min.js".
     * @param  string  $appVersion  Used when the file isn't there.
     */
    public static function distUrl(string $path, string $appVersion): string
    {
        return BASE_URL.'/dist/'.$path.'?v='.self::of(APP_ROOT.'/public/dist/'.$path, $appVersion);
    }
}
