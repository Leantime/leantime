<?php

namespace Leantime\Domain\Api\Events;

use Leantime\Core\Events\Concerns\InteractsWithEvents;
use Leantime\Core\Events\Contracts\LeantimeEvent;

/**
 * Fired after a JSON-RPC method call by a non-session caller (API key, Bearer token, MCP) succeeded. The web UI's own RPC calls do not fire it.
 *
 * Introduced with the class-based event system, so it has no legacy string name.
 */
final class ApiMethodCalled implements LeantimeEvent
{
    use InteractsWithEvents;

    /**
     * @param  string  $method  The normalised method, {module}.{service}.{method} (e.g. tickets.tickets.patch).
     * @param  string  $channel  'api' or 'mcp'.
     * @param  string|null  $client  The app that made the call, when known (an MCP client's name, e.g. claude-ai).
     * @param  string|null  $clientVersion  That app's version, when known.
     * @param  string|null  $via  What passed the call on, when it didn't come directly: 'relay' for Leantime's MCP relay.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $channel,
        public readonly ?string $client = null,
        public readonly ?string $clientVersion = null,
        public readonly ?string $via = null,
    ) {}
}
