<?php

namespace Unit\public;

use Unit\TestCase;

/**
 * A message shown without a page reload (lt:ui:notify) is fetched as JSON and keeps the type the server gave it:
 * an error is red, not shown like a success.
 *
 * Runs leantime.showNotification() from app.js in Node with a stub jQuery. Skipped when Node isn't installed.
 */
final class ShowNotificationTest extends TestCase
{
    private const SHIM = <<<'JS'
        const source = require('fs').readFileSync(process.argv[1], 'utf8');
        const start = source.indexOf('leantime.showNotification = function');
        const end = source.indexOf('window.addEventListener("lt:ui:notify"');
        const shown = [];
        const leantime = { appUrl: '' };
        const jQuery = { get: (url, done) => done(process.argv[2]), growl: (options) => shown.push(options) };
        eval(source.slice(start, end));
        leantime.showNotification();
        process.stdout.write(JSON.stringify(shown));
        JS;

    /** @dataProvider types */
    public function test_a_message_keeps_its_type(string $type, string $style): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            $this->markTestSkipped('Node is not installed.');
        }

        // The keys Notifications::consumeFlashNotification() returns.
        $payload = json_encode(['notification' => 'A message', 'type' => $type, 'eventId' => '']);
        $app = realpath(__DIR__.'/../../../public/assets/js/app/app.js');
        $output = (string) shell_exec('node -e '.escapeshellarg(self::SHIM).' '.escapeshellarg($app).' '.escapeshellarg($payload).' 2>&1');

        $this->assertSame([['message' => 'A message', 'style' => $style, 'html' => true]], json_decode($output, true), $output);
    }

    /** @return array<string, array{string, string}> */
    public static function types(): array
    {
        return ['error' => ['error', 'error'], 'info' => ['info', 'info'], 'success' => ['success', 'success'], 'none given' => ['', 'success']];
    }
}
