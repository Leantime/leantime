<?php

namespace Leantime\Domain\Cron\Services;

use Illuminate\Support\Facades\Log;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\Console\ConsoleKernel;
use Leantime\Core\Events\DispatchesEvents;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Scheduler orchestration. Not part of the JSON-RPC surface (see runScheduledTasks).
 */
class Cron
{
    use DispatchesEvents;

    /** Bound in the container while a page visit, not a scheduler, runs the jobs. */
    public const STARTED_BY_PAGE = 'cron.startedByPage';

    private readonly Environment $environment;

    public function __construct(Environment $environment)
    {
        $this->environment = $environment;
    }

    /**
     * Runs the scheduled tasks (poor man's cron) after the HTTP response has been sent.
     *
     * Encapsulates the deferred-execution orchestration: it disables the user-abort and
     * execution-time limits, runs Laravel's `schedule:run` command through the console kernel,
     * and registers a shutdown function that logs the scheduler output when debug mode is enabled.
     *
     * @return int The exit code returned by the `schedule:run` command.
     *
     * @internal Not exposed over JSON-RPC: the scheduler is triggered by the Cron\Controllers\Run
     *           endpoint or the CLI, never by an arbitrary authenticated API caller.
     */
    public function runScheduledTasks(): int
    {
        ignore_user_abort(true);

        set_time_limit(0);

        // A page comes by at any minute, so also run what came due in between (see MissedJobs).
        app()->instance(self::STARTED_BY_PAGE, true);

        $output = new BufferedOutput;
        $consoleKernel = app()->make(ConsoleKernel::class);
        $result = $consoleKernel->call('schedule:run', [], $output);

        register_shutdown_function(function () use ($output): void {
            if ($this->environment->debug) {
                Log::info('Cron Schedule Output: '.$output->fetch());
            }
        });

        return $result;
    }
}
