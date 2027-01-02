<?php

declare(strict_types=1);

namespace Leantime\Domain\Connector\Support;

use Illuminate\Foundation\Bootstrap\HandleExceptions;

/**
 * Cleans up when PHP stops in the middle, out of memory or time. "catch" and "finally" don't run then.
 */
final class WhenCutOff
{
    /** What the clean-up may use on top, in bytes. */
    private const MEMORY = 32 * 1024 * 1024;

    /** What reporting the error may use before that, in bytes. */
    private const REPORT = 8 * 1024 * 1024;

    private bool $done = false;

    /** @param  \Closure(): void  $cleanUp */
    public function __construct(\Closure $cleanUp)
    {
        // Laravel gives this free before it reports the error. Its own 32 KB aren't enough out of memory, and when
        // the report fails, PHP skips everything after it, also this clean-up.
        HandleExceptions::$reservedMemory = str_repeat('x', self::REPORT);

        register_shutdown_function(function () use ($cleanUp): void {
            if ($this->done) {
                return;
            }
            if (ini_get('memory_limit') !== '-1') {
                ini_set('memory_limit', (string) (memory_get_usage(true) + self::MEMORY));
            }
            $cleanUp();
        });
    }

    /** It went on normally, also when that was an exception. */
    public function done(): void
    {
        $this->done = true;
    }
}
