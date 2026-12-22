<?php

namespace Leantime\Core\Files;

use Illuminate\Filesystem\Filesystem;

/**
 * Files whose new version PHP has to use at once.
 *
 * PHP keeps compiled files in memory (OPcache) and checks them for changes only now and then:
 * every 60 seconds in the official Docker image, never on servers with
 * opcache.validate_timestamps=0. Until then it runs the old version, even when the file was
 * deleted and written again. Use this for PHP files Leantime writes itself (path lists, compiled
 * views) and for plugin files that were replaced.
 *
 * The compiled files are shared by all processes of the web server, but not with the command
 * line. So the request that writes a file drops the old version, not the one that deletes it:
 * that works for changes made on the command line too.
 */
class CompiledPhp extends Filesystem
{
    /**
     * Writes the file in one step and drops PHP's compiled copy of the old one.
     *
     * @param  string  $path
     * @param  string  $content
     * @param  int|null  $mode
     */
    public function replace($path, $content, $mode = null): void
    {
        parent::replace($path, $content, $mode);

        $this->forget($path);
    }

    /**
     * Drops PHP's compiled copy of a file, so the next request compiles it again.
     *
     * Does nothing without OPcache, or where the server doesn't allow it.
     *
     * @param  bool  $onlyWhenChanged  Keep the copy when the file's modification time is the same.
     */
    public function forget(string $path, bool $onlyWhenChanged = false): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, ! $onlyWhenChanged);
        }
    }

    /**
     * Drops PHP's compiled copies of the files below a folder that changed on disk, including
     * files inside phar archives there.
     */
    public function forgetChangedFilesIn(string $folder): void
    {
        $prefix = rtrim($folder, '/').'/';

        foreach ($this->compiledFiles() as $path) {
            if (str_starts_with($path, $prefix) || str_starts_with($path, 'phar://'.$prefix)) {
                $this->forget($path, onlyWhenChanged: true);
            }
        }
    }

    /**
     * Every file PHP holds a compiled copy of. Empty without OPcache, or where the server
     * doesn't allow asking.
     *
     * @return array<int, string>
     */
    protected function compiledFiles(): array
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(true) : false;

        return is_array($status) ? array_column($status['scripts'] ?? [], 'full_path') : [];
    }
}
