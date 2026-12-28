<?php

namespace Leantime\Domain\Plugins\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * One install, update or change of a plugin at a time.
 *
 * It is a cache lock, so it counts on every server that shares the cache. But a server can kill a request that
 * takes too long, without running `finally` or anything else, and its cache lock would block the plugin until it
 * runs out. So the request also holds a file open, which the system lets go of in any case: when that file is
 * free and names the owner of the cache lock, that request is gone and its lock is taken over.
 */
final class PluginLock
{
    private readonly Lock $lock;

    private readonly string $path;

    /** @var resource|null */
    private $file = null;

    public function __construct(private readonly string $name, int $seconds = 900)
    {
        $this->lock = Cache::lock($name, $seconds);
        $this->path = storage_path('framework/cache/'.preg_replace('/[^A-Za-z0-9.]/', '-', $name).'.lock');
    }

    public function get(): bool
    {
        $file = @fopen($this->path, 'c+');
        if ($file !== false && ! flock($file, LOCK_EX | LOCK_NB)) {
            return false;
        }

        // Without a file (a folder that can't be written) it is a cache lock like any other.
        $lastOwner = $file === false ? '' : (string) stream_get_contents($file);
        if ($lastOwner !== '') {
            Cache::restoreLock($this->name, $lastOwner)->release();
        }

        if (! $this->lock->get()) {
            return false;
        }

        if ($file !== false) {
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, $this->lock->owner());
            fflush($file);
            $this->file = $file;
        }

        return true;
    }

    public function release(): void
    {
        $this->lock->release();

        if ($this->file !== null) {
            // The file stays: a request that has it open by now would otherwise hold one nobody else can see.
            ftruncate($this->file, 0);
            fclose($this->file);
            $this->file = null;
        }
    }
}
