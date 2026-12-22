<?php

namespace Unit\app\Core\Sessions;

use Leantime\Core\Sessions\SessionServiceProvider;
use Unit\TestCase;

/**
 * PHP 8.6 warns when Laravel 12's session handlers load (they have no create_sid()). The error handler
 * makes an exception of a warning, so /install answered 500 and nobody could set up Leantime.
 */
class SessionServiceProviderTest extends TestCase
{
    public function test_a_warning_about_a_session_handler_does_not_stop_the_request(): void
    {
        $handler = 'SessionHandlerWithWarning'.uniqid();
        // As PHP does it: the warning comes while the class loads.
        $load = static function (string $class) use ($handler): void {
            if ($class === $handler) {
                trigger_error('missing the create_sid() method which will be required in PHP 9.0', E_USER_WARNING);
                eval('class '.$class.' {}');
            }
        };
        $throw = static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        };

        spl_autoload_register($load, true, true);
        set_error_handler($throw);

        try {
            (fn () => self::loadSessionHandler($handler))->bindTo(null, SessionServiceProvider::class)();

            $this->assertTrue(class_exists($handler, false));
            // Only for that class: everything after it is reported as before.
            $this->assertSame($throw, set_error_handler(null));
            restore_error_handler();
        } finally {
            restore_error_handler();
            spl_autoload_unregister($load);
        }
    }

    public function test_the_session_starts_with_the_handler_of_its_driver(): void
    {
        (new SessionServiceProvider(app()))->register();
        config(['useRedis' => false, 'session.driver' => 'file']);

        $this->assertInstanceOf(\Illuminate\Session\FileSessionHandler::class, app('session')->driver()->getHandler());
    }
}
