<?php

namespace Leantime\Domain\Auth\Controllers;

use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Controller\Controller;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Heartbeat of idleTimeout.js: the person is active on a page that is already open, so the idle
 * timeout starts over. An expired session never gets here, the AuthenticateSession middleware
 * ends it first.
 */
class KeepAlive extends Controller
{
    private IdleTimeout $idleTimeout;

    /**
     * init - initialize private variables
     */
    public function init(IdleTimeout $idleTimeout): void
    {
        $this->idleTimeout = $idleTimeout;
    }

    /**
     * post - record activity
     */
    public function post(array $params): Response
    {
        $this->idleTimeout->recordActivity(session()->driver());

        return new JsonResponse(['status' => 'ok']);
    }
}
