<?php

namespace Unit\app\Domain\Menu\Services;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Domain\Menu\Repositories\Menu as MenuRepository;
use Leantime\Domain\Menu\Services\Menu;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Setting\Services\Setting;
use Leantime\Domain\Users\Services\Users;
use Unit\TestCase;

/**
 * Unit tests for the pure project-selector helper logic extracted from the
 * Menu ProjectSelector HxController into the Menu service.
 */
final class MenuServiceTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    /**
     * Builds a Menu service with stubbed collaborators. The helpers under test
     * (settings link + redirect url) do not touch any collaborator, so the
     * dependencies just need to exist.
     */
    private function makeService(): Menu
    {
        return new Menu(
            $this->make(ProjectService::class),
            $this->make(Users::class),
            $this->make(Setting::class),
            $this->make(MenuRepository::class),
        );
    }

    public function test_settings_link_is_populated_for_project_menu(): void
    {
        $service = $this->makeService();

        $link = $service->getProjectSelectorSettingsLink('project');

        $this->assertSame('projects', $link['module']);
        $this->assertSame('showProject', $link['action']);
        $this->assertArrayHasKey('label', $link);
        $this->assertArrayHasKey('settingsIcon', $link);
        $this->assertArrayHasKey('settingsTooltip', $link);
    }

    public function test_settings_link_is_populated_for_default_menu(): void
    {
        $service = $this->makeService();

        $link = $service->getProjectSelectorSettingsLink('default');

        $this->assertSame('projects', $link['module']);
        $this->assertSame('showProject', $link['action']);
    }

    public function test_settings_link_is_empty_for_other_menu_types(): void
    {
        $service = $this->makeService();

        $link = $service->getProjectSelectorSettingsLink('personal');

        $this->assertSame([
            'label' => '',
            'module' => '',
            'action' => '',
            'settingsIcon' => '',
            'settingsTooltip' => '',
        ], $link);
    }

    public function test_redirect_url_rewrites_show_project_to_dashboard(): void
    {
        $service = $this->makeService();

        $this->assertSame(
            '/dashboard/show',
            $service->getProjectSelectorRedirectUrl('/projects/showProject/5')
        );
    }

    public function test_redirect_url_is_unchanged_for_other_uris(): void
    {
        $service = $this->makeService();

        $this->assertSame(
            '/tickets/showKanban',
            $service->getProjectSelectorRedirectUrl('/tickets/showKanban')
        );
    }

    /**
     * The project selector and the left menu each have their own service instance, so the list has
     * to be shared through the request.
     */
    public function test_the_project_list_is_built_once_per_page(): void
    {
        $builds = 0;
        $makeService = function () use (&$builds): Menu {
            return $this->make(Menu::class, [
                'getUserProjectList' => function (int $userId, $client = null) use (&$builds): array {
                    $builds++;

                    return ['userId' => $userId, 'client' => $client];
                },
            ]);
        };
        $page = new IncomingRequest;

        $selector = $makeService()->getProjectListForPage($page, 7);
        $leftMenu = $makeService()->getProjectListForPage($page, 7);

        $this->assertSame(1, $builds);
        $this->assertSame($selector, $leftMenu);

        // Another filter, another person or another page never get this list.
        $this->assertSame(['userId' => 7, 'client' => 3], $makeService()->getProjectListForPage($page, 7, 3));
        $this->assertSame(['userId' => 8, 'client' => null], $makeService()->getProjectListForPage($page, 8));
        $makeService()->getProjectListForPage(new IncomingRequest, 7);
        $this->assertSame(4, $builds);
    }

    public function test_grouping_options_come_from_the_language_file(): void
    {
        // Distinct values, so the test fails if a label goes back to hard-coded English.
        app(Language::class)->mergeLanguageArray([
            'label.group_by_project_structure' => 'structure label',
            'label.group_by_client' => 'client label',
            'label.no_group' => 'none label',
        ]);

        $this->assertSame([
            'structure' => 'structure label',
            'client' => 'client label',
            'none' => 'none label',
        ], $this->makeService()->getProjectSelectorGroupingOptions());
    }
}
