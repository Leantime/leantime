<?php

namespace Unit\app\Domain\Plugins\Support;

use Illuminate\Support\Facades\Cache;
use Leantime\Domain\Plugins\Support\PluginLock;
use Unit\TestCase;

/**
 * One install of a plugin at a time, and none that blocks the next one after the server killed it.
 */
final class PluginLockTest extends TestCase
{
    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->name = 'plugins.test.'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @unlink($this->path());
        parent::tearDown();
    }

    private function path(): string
    {
        return storage_path('framework/cache/'.$this->name.'.lock');
    }

    public function test_only_one_has_it_until_it_is_released(): void
    {
        $first = new PluginLock($this->name);
        $second = new PluginLock($this->name);

        $this->assertTrue($first->get());
        $this->assertFalse($second->get());
        $second->release();
        $this->assertFalse($second->get(), 'only who has it can release it');

        $first->release();
        $this->assertSame('', file_get_contents($this->path()), 'no owner is left behind');
        $this->assertTrue($second->get());
        $second->release();
    }

    public function test_a_killed_request_does_not_block_the_next_one(): void
    {
        $killed = new PluginLock($this->name);
        $this->assertTrue($killed->get());

        // What the system does with a killed process: its files are closed, and nothing else runs.
        fclose((new \ReflectionProperty($killed, 'file'))->getValue($killed));
        $this->assertFalse(Cache::lock($this->name, 5)->get(), 'the cache lock is still there');

        $next = new PluginLock($this->name);
        $this->assertTrue($next->get());
        $next->release();
    }

    public function test_a_request_that_opened_the_file_before_the_release_still_has_the_one_everybody_sees(): void
    {
        $first = new PluginLock($this->name);
        $this->assertTrue($first->get());
        $file = fopen($this->path(), 'c+');
        $first->release();

        // Without this, it would write its owner in a file without a name, and nobody could take over its lock.
        clearstatcache();
        $this->assertSame(fstat($file)['ino'], fileinode($this->path()));
        fclose($file);
    }

    public function test_a_lock_from_another_server_counts(): void
    {
        $elsewhere = Cache::lock($this->name, 60);
        $this->assertTrue($elsewhere->get());

        // Also when this server has an old file of its own.
        file_put_contents($this->path(), 'an-owner-from-before');
        $this->assertFalse((new PluginLock($this->name))->get());

        $elsewhere->release();
    }
}
