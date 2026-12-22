<?php

namespace Leantime\Core\Sessions;

use Exception;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Files\CompiledPhp;

/**
 * Cached path lists in storage/framework (viewPaths, composerPaths).
 *
 * They never expire on their own: plugin changes, `system:update` and `cache:clearAll` delete
 * them. Each one is stamped with the Leantime version that wrote it, and a manifest from another
 * version counts as missing. Which plugins load depends on the version (the compatibility guard
 * leaves out plugins that don't support it), and an update finished in the web updater deletes
 * neither file, so a plugin that becomes compatible again would otherwise stay without its views
 * or composers.
 *
 * PHP can go on using its compiled copy of a list that was replaced ({@see CompiledPhp}). Each list
 * therefore holds the time it was written, which is also the file's modification time. When the
 * two differ, PHP used an old copy: plugins changed since, on this web server or on the command line.
 */
class PathManifestRepository
{
    /**
     * The application implementation.
     *
     * @var \Illuminate\Contracts\Foundation\Application
     */
    protected $app;

    /**
     * The filesystem instance.
     *
     * @var \Leantime\Core\Files\CompiledPhp
     */
    protected $files;

    /**
     * The path to the manifest file.
     *
     * @var string
     */
    protected $manifestPath;

    /**
     * Create a new service repository instance.
     *
     * @return void
     */
    public function __construct(ApplicationContract $app, CompiledPhp $files, private AppSettings $appSettings)
    {
        $this->app = $app;
        $this->files = $files;
        $this->manifestPath = storage_path('framework');

    }

    /**
     * Load a manifest written by {@see writeManifest()} for the running Leantime version.
     *
     * @return array|null Null when there is none, or it was written by another version.
     */
    public function loadManifest(string $manifestName)
    {
        $manifestFile = $this->manifestPath.'/'.$manifestName.'.php';

        if (! $this->files->exists($manifestFile)) {
            return null;
        }

        // Asked right after exists(), this answers from the same look at the file.
        $writtenAt = $this->files->lastModified($manifestFile);
        $manifest = $this->files->getRequire($manifestFile);

        if (! $this->isCurrent($manifest, $writtenAt)) {
            $this->forgetCompiledCopies($manifestFile);
            $manifest = $this->files->getRequire($manifestFile);

            // Still not: written before lists held their time, or copied, for example to a new
            // server. Write it again.
            if (! $this->isCurrent($manifest, $writtenAt)) {
                return null;
            }
        }

        if (! is_array($manifest) || ! isset($manifest[$manifestName])) {
            return null;
        }

        if (($manifest['appVersion'] ?? null) !== $this->appSettings->appVersion) {
            return null;
        }

        return array_merge(['when' => []], $manifest[$manifestName]);
    }

    /**
     * Whether PHP returned the list that is on disk now, not an older compiled copy.
     *
     * @param  mixed  $manifest  What the file returned.
     * @param  int  $writtenAt  The file's modification time.
     */
    private function isCurrent(mixed $manifest, int $writtenAt): bool
    {
        // Null: the disk can't keep the exact time, see writeManifest().
        return is_array($manifest)
            && array_key_exists('writtenAt', $manifest)
            && in_array($manifest['writtenAt'], [null, $writtenAt], true);
    }

    /**
     * Determine if the manifest should be compiled.
     *
     * @param  array|null  $manifest
     * @param  array  $paths
     * @return bool
     */
    public function shouldRefresh($manifest, $paths)
    {
        return is_null($manifest) || $manifest != $paths;
    }

    /**
     * Create a fresh service manifest data structure.
     *
     * @param  string  $manifestName
     * @return array
     */
    protected function freshManifest($manifestName, array $paths)
    {
        return [$manifestName => $paths, 'appVersion' => $this->appSettings->appVersion, 'writtenAt' => time()];
    }

    /**
     * Write the service manifest file to disk.
     *
     * @return array
     *
     * @throws \Exception
     */
    public function writeManifest(string $manifestName, array $paths)
    {
        if (! is_writable($dirname = dirname($this->manifestPath.'/'.$manifestName.'.php'))) {
            throw new Exception("The {$dirname} directory must be present and writable.");
        }

        $manifest = $this->freshManifest($manifestName, $paths);

        $manifestFile = $this->manifestPath.'/'.$manifestName.'.php';
        $this->files->replace($manifestFile, '<?php return '.var_export($manifest, true).';');
        @touch($manifestFile, $manifest['writtenAt']);
        clearstatcache(false, $manifestFile);

        // A disk that can't keep the exact time: go without it, or every request would write the list.
        if ($this->files->lastModified($manifestFile) !== $manifest['writtenAt']) {
            $manifest['writtenAt'] = null;
            $this->files->replace($manifestFile, '<?php return '.var_export($manifest, true).';');
        }

        $this->forgetCompiledCopies($manifestFile);

        return array_merge(['when' => []], $manifest[$manifestName]);
    }

    /**
     * Drops PHP's compiled copies of a list, and of the plugin files and compiled views that changed
     * with it. Runs once per plugin change: when a list is written, and when a web server finds a
     * list that was written on the command line.
     */
    private function forgetCompiledCopies(string $manifestFile): void
    {
        $this->files->forget($manifestFile);
        $this->files->forgetChangedFilesIn(APP_ROOT.'/app/Plugins');
        $this->files->forgetChangedFilesIn((string) config('view.compiled'));
    }
}
