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
     * The "?v=" value for a file whose address the page may change to a neighbour's: switching between
     * light.css and dark.css keeps the "?v=". So all files of that type in the folder share the newest time.
     *
     * @param  string  $file  Full path on disk.
     * @param  string  $fallback  Used when there is no such file, normally the app version.
     */
    public static function ofFolder(string $file, string $fallback): string
    {
        $times = array_filter(array_map(
            filemtime(...),
            glob(dirname($file).'/*.'.pathinfo($file, PATHINFO_EXTENSION)) ?: []
        ));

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
