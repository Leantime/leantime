<?php

namespace Leantime\Core\Bootstrap;

use Illuminate\Contracts\Foundation\Application;

/**
 * Stops PHP from printing errors, right before the error handler starts and reports them instead.
 *
 * Laravel's error handler does the same, but as its last step. A notice about a later PHP version that
 * comes up while it starts, or while it reports another one, was printed above the page. Then no cookie
 * can be set, so nobody can set up Leantime or sign in.
 */
class HideErrorOutput
{
    public function bootstrap(Application $app): void
    {
        if (! $app->environment('testing')) {
            ini_set('display_errors', 'Off');
        }
    }
}
