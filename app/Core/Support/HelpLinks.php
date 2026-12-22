<?php

namespace Leantime\Core\Support;

/**
 * The help pages behind Leantime's error messages, in one place.
 *
 * Messages ask for their link with the `problemHelp` filter and work without it. The docs keep
 * these addresses for good (scripts/check-app-links.mjs in Leantime/docs), because installed
 * versions link to them for years. Only add an address that is live and on that list.
 */
class HelpLinks
{
    private const DOCS = 'https://docs.leantime.io';

    /** What went wrong => the page and section that explains it. */
    private const PAGES = [
        'database-connection' => '/installation/common-issues/#install-database-connection',
        'install-incomplete' => '/installation/common-issues/#install-incomplete',
        'install-has-data' => '/installation/common-issues/#install-has-data',
        'backup' => '/installation/backup-restore/#backup-before-update-failed',
        'database-update' => '/installation/upgrade-guide/#database-update-failed',
        'email' => '/installation/email-configuration/#email-not-sent',
        'marketplace-unreachable' => '/installation/plugin-installation/#marketplace-unreachable',
        'plugin-wont-enable' => '/installation/plugin-installation/#plugin-wont-enable',
        'plugin-files-missing' => '/installation/plugin-installation/#plugin-disappears-after-container-restart',
    ];

    /**
     * The address of the help page for a problem, or null when there is none.
     */
    public static function url(string $problem): ?string
    {
        return isset(self::PAGES[$problem]) ? self::DOCS.self::PAGES[$problem] : null;
    }

    /**
     * The help link to add to a message: a link on a page, a plain address on the command line.
     *
     * @param  string  $problem  A key of PAGES.
     * @param  bool  $asText  True for the command line.
     * @return string Empty when there is no page for the problem.
     */
    public static function forMessage(string $problem, bool $asText = false): string
    {
        $url = self::url($problem);
        if ($url === null) {
            return '';
        }

        if ($asText) {
            return __('links.problem_help').': '.$url;
        }

        return '<p class="problemHelp"><a href="'.e($url).'" target="_blank" rel="noopener">'.e(__('links.problem_help')).'</a></p>';
    }
}
