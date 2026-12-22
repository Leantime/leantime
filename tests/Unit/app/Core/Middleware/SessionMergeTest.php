<?php

namespace Unit\app\Core\Middleware;

use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Http\ApiRequest;
use Leantime\Core\Middleware\StartSession;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * Regression coverage for the optimistic session-concurrency strategy in
 * StartSession. The original blanket-locking existed because a no-lock version
 * lost session writes: two concurrent requests would each overwrite the whole
 * session blob, clobbering each other (e.g. a project switch reverted by a
 * background widget). The merge-on-write strategy must persist ONLY the keys a
 * request actually changed, re-reading the freshest state first, so a concurrent
 * writer's keys survive.
 */
class SessionMergeTest extends TestCase
{
    private function middleware(): StartSession
    {
        return new StartSession(app('session'));
    }

    private function invokeDiff(array $initial, array $current): array
    {
        $method = new ReflectionMethod(StartSession::class, 'diffSession');
        $method->setAccessible(true);

        return $method->invoke($this->middleware(), $initial, $current);
    }

    private function invokeMerge(Store $session, array $changed, array $removed): void
    {
        $method = new ReflectionMethod(StartSession::class, 'mergeSessionChanges');
        $method->setAccessible(true);
        $method->invoke($this->middleware(), $session, $changed, $removed);
    }

    public function test_diff_detects_added_changed_and_removed_keys(): void
    {
        [$changed, $removed] = $this->invokeDiff(
            ['currentProject' => 1, 'keep' => 'same', 'goingAway' => 'x'],
            ['currentProject' => 2, 'keep' => 'same', 'brandNew' => 'y'],
        );

        $this->assertSame(['currentProject' => 2, 'brandNew' => 'y'], $changed);
        $this->assertSame(['goingAway'], $removed);
    }

    public function test_pure_read_produces_no_diff(): void
    {
        [$changed, $removed] = $this->invokeDiff(
            ['currentProject' => 1, 'nested' => ['a' => 1]],
            ['currentProject' => 1, 'nested' => ['a' => 1]],
        );

        $this->assertSame([], $changed);
        $this->assertSame([], $removed);
    }

    /**
     * The core race: request B loads the session, request A switches the project
     * and commits first, then B persists. B only changed `lastPage`, so the merge
     * must keep A's `currentProject = 2` rather than reverting it to the value B
     * originally loaded.
     */
    public function test_merge_preserves_a_concurrent_writers_key(): void
    {
        $handler = new ArraySessionHandler(120);
        $name = 'leantime_session';
        // Store::setId() rejects ids that aren't 40-char alphanumeric and
        // generates a random one instead, so the id must be a valid session id
        // for the three stores to share state through the handler.
        $id = str_repeat('a', 40);

        // Seed the persisted session.
        $seed = new Store($name, $handler, $id);
        $seed->start();
        $seed->put('currentProject', 1);
        $seed->put('userdata.id', 99);
        $seed->save();

        // Request B starts and loads the current state.
        $requestB = new Store($name, $handler, $id);
        $requestB->start();
        $bInitial = $requestB->all();
        $requestB->put('lastPage', '/dashboard/home'); // B's only change

        // Request A switches the project and commits BEFORE B persists.
        $requestA = new Store($name, $handler, $id);
        $requestA->start();
        $requestA->put('currentProject', 2);
        $requestA->save();

        // B persists via the merge strategy (diff of B's change against B's snapshot).
        [$changed, $removed] = $this->invokeDiff($bInitial, $requestB->all());
        $this->invokeMerge($requestB, $changed, $removed);

        // Read the final persisted state.
        $verify = new Store($name, $handler, $id);
        $verify->start();

        $this->assertSame(2, $verify->get('currentProject'), 'concurrent project switch was clobbered');
        $this->assertSame('/dashboard/home', $verify->get('lastPage'), 'B\'s own write was lost');
        $this->assertSame(99, $verify->get('userdata.id'), 'untouched key was dropped');
    }

    /**
     * A slow page load that finishes after a later heartbeat must not turn the idle time back.
     */
    public function test_merge_never_moves_the_last_activity_back(): void
    {
        $handler = new ArraySessionHandler(120);
        $id = str_repeat('a', 40);

        $stored = new Store('leantime_session', $handler, $id);
        $stored->start();
        $stored->put(IdleTimeout::SESSION_KEY, 2000);
        $stored->save();

        foreach ([1970 => 2000, 2030 => 2030] as $written => $expected) {
            $this->invokeMerge(new Store('leantime_session', $handler, $id), [IdleTimeout::SESSION_KEY => $written], []);

            $verify = new Store('leantime_session', $handler, $id);
            $verify->start();
            $this->assertSame($expected, $verify->get(IdleTimeout::SESSION_KEY));
        }
    }

    /**
     * Browser JSON-RPC calls don't save the session, except for the start of its idle time: without
     * it, each call would start the time over. Other changes, and calls without the browser's
     * AJAX header, still save nothing.
     */
    public function test_an_ajax_api_call_saves_only_the_start_of_the_idle_time(): void
    {
        $handler = new ArraySessionHandler(120);

        foreach (['a' => true, 'b' => false] as $letter => $isAjax) {
            $id = str_repeat($letter, 40);
            $stored = new Store('leantime_session', $handler, $id);
            $stored->start();
            $stored->put('userdata', ['id' => 7]);
            $stored->save();

            $request = ApiRequest::create('/api/jsonrpc', 'POST', server: $isAjax ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
            $request->cookies->set('leantime_session', $id);
            $session = new Store('leantime_session', $handler, $id);

            $method = new ReflectionMethod(StartSession::class, 'handleStatelessRequest');
            $method->invoke($this->middleware(), $request, $session, function () use ($session) {
                $session->put(IdleTimeout::SESSION_KEY, 2000);
                $session->put('other', 'change');

                return new Response('ok');
            });

            $verify = new Store('leantime_session', $handler, $id);
            $verify->start();
            $this->assertSame($isAjax ? 2000 : null, $verify->get(IdleTimeout::SESSION_KEY));
            $this->assertFalse($verify->has('other'));
            $this->assertSame(7, $verify->get('userdata.id'));
        }
    }

    public function test_merge_applies_removed_keys(): void
    {
        $handler = new ArraySessionHandler(120);
        $name = 'leantime_session';
        $id = str_repeat('b', 40);

        $seed = new Store($name, $handler, $id);
        $seed->start();
        $seed->put('currentIdeaCanvas', 5);
        $seed->put('currentProject', 3);
        $seed->save();

        $request = new Store($name, $handler, $id);
        $request->start();
        $initial = $request->all();
        $request->forget('currentIdeaCanvas');

        [$changed, $removed] = $this->invokeDiff($initial, $request->all());
        $this->invokeMerge($request, $changed, $removed);

        $verify = new Store($name, $handler, $id);
        $verify->start();

        $this->assertFalse($verify->has('currentIdeaCanvas'), 'removed key should not be persisted');
        $this->assertSame(3, $verify->get('currentProject'));
    }

    public function test_rotated_session_id_is_not_resurrected_by_a_late_writer(): void
    {
        $handler = new ArraySessionHandler(120);
        $oldId = str_repeat('a', 40);

        $stale = new Store('leantime', $handler, $oldId);
        $stale->start();
        $stale->put('userdata', ['id' => 5]);
        $stale->save();

        $middleware = $this->middleware();
        $request = \Leantime\Core\Http\IncomingRequest::create('/auth/logout');

        $retire = new ReflectionMethod(StartSession::class, 'retireSessionId');
        $retire->setAccessible(true);
        $retire->invoke($middleware, $request, $stale, $oldId);

        $this->assertSame('', $handler->read($oldId), 'retiring destroys the stored data');

        // A concurrent request that began on the old id finishes after the rotation.
        $this->invokeMerge($stale, ['userdata' => ['id' => 5, 'name' => 'late']], []);

        $this->assertSame('', $handler->read($oldId), 'a late writer must not recreate the retired session');

        $isRetired = new ReflectionMethod(StartSession::class, 'isRetiredSessionId');
        $isRetired->setAccessible(true);
        $this->assertTrue($isRetired->invoke($middleware, $oldId));
        $this->assertFalse($isRetired->invoke($middleware, str_repeat('b', 40)));
    }

    public function test_write_that_races_the_retirement_is_wiped_after_the_fact(): void
    {
        $handler = new ArraySessionHandler(120);
        $oldId = str_repeat('c', 40);

        $stale = new Store('leantime', $handler, $oldId);
        $stale->start();

        // Simulate the interleaving: the writer passed its pre-check, then the id got retired
        // (tombstone + destroy) before the writer's save landed.
        $middleware = new class(app('session')) extends StartSession
        {
            public bool $retireDuringWrite = true;

            public string $idToRetire = '';

            protected function isRetiredSessionId(?string $sessionId): bool
            {
                if ($this->retireDuringWrite) {
                    $this->retireDuringWrite = false;

                    \Illuminate\Support\Facades\Cache::put('session-retired:'.$this->idToRetire, true, 60);

                    return false;
                }

                return parent::isRetiredSessionId($sessionId);
            }
        };
        $middleware->idToRetire = $oldId;

        $merge = new ReflectionMethod(StartSession::class, 'mergeSessionChanges');
        $merge->setAccessible(true);
        $merge->invoke($middleware, $stale, ['userdata' => ['id' => 5]], []);

        $this->assertSame('', $handler->read($oldId), 'the post-write check removes a write that raced the retirement');
    }
}
