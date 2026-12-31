<?php

namespace Leantime\Domain\Plugins\Exceptions;

use Leantime\Core\Exceptions\LeantimeException;

/**
 * Leantime doesn't install, update or delete a plugin here, and nothing was changed. The message says
 * why, for the page, the commands and the API (HTTP 409 / JSON-RPC -32005).
 */
class PluginChangeRefusedException extends LeantimeException
{
    protected int $statusCode = 409;

    protected int $rpcCode = -32005;

    /**
     * LEAN_PLUGINS_READ_ONLY is on: the plugin folder is looked after by whoever runs the server.
     */
    public static function readOnly(): self
    {
        return new self((string) __('notification.plugins_read_only'));
    }

    /**
     * A plugin has to be turned off before it can be deleted.
     *
     * @param  string  $name  The plugin's name, as people know it.
     */
    public static function stillOn(string $name): self
    {
        return new self(sprintf(__('notification.plugin_turn_off_first'), $name));
    }
}
