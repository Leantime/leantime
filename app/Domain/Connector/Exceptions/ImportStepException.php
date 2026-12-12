<?php

namespace Leantime\Domain\Connector\Exceptions;

/**
 * An import step that can't go on, for example because the file was replaced in another tab.
 *
 * It carries the language key of the message to show and the step to start again from, so the
 * controller can show the message and send the person back.
 */
class ImportStepException extends \RuntimeException
{
    /**
     * @param  string  $notificationKey  Language key of the message to show.
     * @param  string  $restartStep  The wizard step to start again from.
     * @param  int|null  $integrationId  The integration to start again with, if any.
     */
    public function __construct(
        public readonly string $notificationKey,
        public readonly string $restartStep = 'connect',
        public readonly ?int $integrationId = null,
    ) {
        parent::__construct($notificationKey);
    }
}
