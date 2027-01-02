<?php

namespace Tests\Support\Helper;

use Codeception\Module;
use Leantime\Core\Application;

class Api extends Module
{
    protected Application $app;

    public function _initialize(): void
    {
        $this->app = require dirname(__DIR__, 2).'/bootstrap.php';

    }

    public function getApplication(): Application
    {
        return $this->app;
    }

    public function haveHttpHeader($header, $value): void
    {
        $this->getModule('REST')->haveHttpHeader($header, $value);
    }
}
