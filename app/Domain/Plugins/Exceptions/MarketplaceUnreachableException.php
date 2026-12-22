<?php

namespace Leantime\Domain\Plugins\Exceptions;

/**
 * The marketplace gave no usable answer: no connection, a timeout, an error page instead of data.
 *
 * Not for an answer that refuses something (a wrong license key) or lists no plugins. The message is
 * for the administrator; what went wrong technically is in the previous exception and in the log.
 */
class MarketplaceUnreachableException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct((string) __('notification.marketplace_unreachable'), 0, $previous);
    }
}
