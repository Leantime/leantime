<?php

namespace Leantime\Views\Composers;

use Leantime\Core\Auth\IdleTimeout;
use Leantime\Core\Configuration\AppSettings;
use Leantime\Core\Configuration\Environment;
use Leantime\Core\UI\Composer;

class PageBottom extends Composer
{
    /**
     * @var array|string[]
     */
    public static array $views = [
        'global::sections.pageBottom',
    ];

    protected AppSettings $settings;

    protected Environment $environment;

    protected IdleTimeout $idleTimeout;

    public function init(AppSettings $settings, Environment $environment, IdleTimeout $idleTimeout): void
    {
        $this->idleTimeout = $idleTimeout;
        $this->settings = $settings;
        $this->environment = $environment;
    }

    public function with(): array
    {
        $loggedIn = session()->exists('userdata');

        return [
            'version' => $this->settings->appVersion,
            'poorMansCron' => $this->environment->get('poorMansCron'),
            'loggedIn' => $loggedIn,
            'idleTimeoutMinutes' => $loggedIn ? $this->idleTimeout->minutes() : 0,
        ];
    }
}
