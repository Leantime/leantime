<?php

namespace Leantime\Core\Events;

use Leantime\Core\Auth\Permissions\GuardedServices;

trait DispatchesEvents
{
    /**
     * Event context per class. Keyed by class because subclasses share their parent's statics:
     * a single cached string would name every BaseService/Repository/Controller subclass's
     * events after whichever subclass dispatched first in the request.
     *
     * @var array<class-string, string>
     */
    private static array $event_contexts = [];

    /**
     * dispatches an event with context
     */
    public static function dispatch_event(string $hook, mixed $available_params = [], string|int|null $function = null): void
    {
        EventDispatcher::dispatch_event($hook, $available_params, static::get_event_context($function));
    }

    // The new dispatchEvent method is below. We're keeping both for backwards compatibility until v4.0
    // Temporary for backwards compatibility
    public static function dispatchEvent(string $hook, mixed $available_params = [], string|int|null $function = null): void
    {
        EventDispatcher::dispatch_event($hook, $available_params, static::get_event_context($function));
    }

    /**
     * dispatches a filter with context
     */
    public static function dispatch_filter(string $hook, mixed $payload, mixed $available_params = [], string|int|null $function = null): mixed
    {
        return EventDispatcher::dispatch_filter($hook, $payload, $available_params, static::get_event_context($function));
    }

    // The new dispatchEvent method is below. We're keeping both for backwards compatibility until v4.0
    // Temporary for backwards compatibility
    public static function dispatchFilter(string $hook, mixed $payload, mixed $available_params = [], string|int|null $function = null): mixed
    {
        return EventDispatcher::dispatch_filter($hook, $payload, $available_params, static::get_event_context($function));
    }

    /**
     * Gets the context of the event
     */
    protected static function get_event_context($function): string
    {
        $eventContext = (self::$event_contexts[static::class] ??= static::set_class_context()).'.';

        if (! empty($function) && is_string($function) && ! is_numeric($function)) {

            $function = $function;

            // If context starts with leantime, the full context was provided by caller
            if (str_starts_with($function, 'leantime.')) {
                $eventContext = '';
            }

        } else {
            $function = static::get_function_context(is_numeric($function) ? (int) $function : null);
        }

        return $eventContext.$function;
    }

    /**
     * Gets the class Context based on path, this uses the same method as the autoloader
     * Helps create unique strings for events/filters
     */
    protected static function set_class_context(): string
    {
        // A service called through JSON-RPC or MCP is a guarded subclass (GuardedServices): its
        // events keep the service's own name, so existing listeners still match.
        return str_replace('\\', '.', strtolower(GuardedServices::originalClass(static::class)));
    }

    /**
     * Gets the caller function name.
     *
     * Uses debug_backtrace with limited depth and no args instead of
     * Exception::getTrace() to avoid the overhead of creating a full
     * exception object on every event dispatch (~60 times per request).
     */
    protected static function get_function_context(?int $functionInt = null): string
    {
        $tracePointer = is_int($functionInt) ? $functionInt : 3;

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $tracePointer + 1);

        return $trace[$tracePointer]['function'] ?? '';
    }
}
