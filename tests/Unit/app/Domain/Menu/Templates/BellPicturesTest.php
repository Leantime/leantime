<?php

namespace Unit\app\Domain\Menu\Templates;

use Unit\TestCase;

/**
 * The bell's list is printed closed on every page, with up to 100 notifications. Each different
 * author's picture is a request of its own, so the pictures wait until the list is open.
 */
final class BellPicturesTest extends TestCase
{
    public function test_every_author_picture_waits_until_it_is_seen(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Menu/Templates/headMenu.blade.php');

        preg_match_all('/<img[^>]*profileImage=\{\{ \$notif\[[^>]*>/', $template, $pictures);

        $this->assertCount(2, $pictures[0], 'one in Notifications, one in Mentions');
        foreach ($pictures[0] as $picture) {
            $this->assertStringContainsString('loading="lazy"', $picture);
        }
    }
}
