<?php

namespace Leantime\Core\Sessions;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\SessionManager;
use Illuminate\Session\SessionServiceProvider as LaravelSessionServiceProvider;
use Leantime\Core\Middleware\StartSession;

class SessionServiceProvider extends LaravelSessionServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->registerSessionManager();

        $this->registerSessionDriver();

        $this->app->singleton(StartSession::class, function ($app): StartSession {
            return new StartSession($app->make(SessionManager::class), function () use ($app) {
                return $app->make(CacheFactory::class);
            });
        });

    }

    /**
     * Register the session manager instance.
     *
     * @return void
     *
     * @override
     */
    protected function registerSessionManager()
    {

        $this->app->singleton('session', function ($app): SessionManager {

            // Switch to redis as session store when setting useRedis is set
            if (! empty($app['config']['useRedis'])) {

                $app['config']->set('session.driver', 'redis');
                $app['config']->set('session.connection', 'sessions');

            } else {

                // Ensure session base path exists:
                if (! is_dir(storage_path('framework/sessions')) && ! mkdir(
                    $concurrentDirectory = storage_path('framework/sessions'),
                    0755,
                    true
                ) && ! is_dir(
                    $concurrentDirectory
                )) {
                    throw new \RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
                }

            }

            // The array handler too: requests to the API use it, whatever is set here (StartSession).
            self::loadSessionHandler(ArraySessionHandler::class);
            self::loadSessionHandler(empty($app['config']['useRedis']) ? FileSessionHandler::class : CacheBasedSessionHandler::class);

            return new \Illuminate\Session\SessionManager($app);
        });
    }

    /**
     * Loads one of Laravel's session handlers before anything uses it, without PHP's warnings about the class.
     *
     * PHP 8.6 warns that a session handler without create_sid() stops working in PHP 9. It does so each
     * time the class loads, and the error handler makes an exception of every warning. Laravel 13 has
     * the method, Laravel 12 won't get it: with Laravel 13 this can go.
     *
     * @param  class-string  $handler
     */
    protected static function loadSessionHandler(string $handler): void
    {
        set_error_handler(static fn (): bool => true);

        try {
            class_exists($handler);
        } finally {
            restore_error_handler();
        }
    }
}
