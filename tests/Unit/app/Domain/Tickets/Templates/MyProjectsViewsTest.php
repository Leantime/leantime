<?php

namespace Unit\app\Domain\Tickets\Templates;

use Codeception\Test\Feature\Stub;
use Illuminate\Support\Facades\Gate;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Clients\Services\Clients;
use Leantime\Domain\Menu\Services\Menu;
use Leantime\Domain\Projects\Controllers\ShowMy;
use Leantime\Domain\Projects\Services\Projects;
use Leantime\Domain\Tickets\Controllers\RoadmapAll;
use Leantime\Domain\Tickets\Services\Tickets;
use Unit\TestCase;

/**
 * My Projects has three views: Card, Timeline and Table. Card had no way to the other two, and its
 * client filter lay under "My favorites", which took the click (#4493). The Client filter of the
 * Timeline sent a name the page doesn't read, so every client showed everything.
 */
final class MyProjectsViewsTest extends TestCase
{
    use Stub;

    private function source(string $path): string
    {
        return (string) file_get_contents(APP_ROOT.'/app/Domain/'.$path);
    }

    public function test_all_three_views_show_the_same_tabs(): void
    {
        foreach (['Projects/Templates/projectHub', 'Tickets/Templates/roadmapAll', 'Tickets/Templates/showAllMilestonesOverview'] as $view) {
            $this->assertStringContainsString('<x-tickets::portfolio-tabs', $this->source($view.'.blade.php'), $view);
        }
    }

    public function test_the_timelines_client_filter_sends_what_the_page_reads(): void
    {
        $this->assertStringContainsString("\$_GET['client']", $this->source('Tickets/Controllers/RoadmapAll.php'));

        preg_match_all('/tickets\/roadmapAll\?(\w+)=/', $this->source('Tickets/Templates/roadmapAll.blade.php'), $names);
        $this->assertSame(['client'], $names[1]);
    }

    public function test_the_card_views_client_filter_sits_in_the_tab_bar(): void
    {
        $page = $this->source('Projects/Templates/projectHub.blade.php');
        $tabBar = substr($page, 0, (int) strpos($page, '</x-tickets::portfolio-tabs>'));

        $this->assertStringContainsString('/projects/showMy?client=', $tabBar);
        $this->assertSame(1, substr_count($page, '<x-global::actions.dropdown'), 'one filter');
        $this->assertStringContainsString("@include('projects::partials.projectHubProjects')", $page);
        $this->assertStringNotContainsString('<x-global::actions.dropdown', $this->source('Projects/Templates/partials/projectHubProjects.blade.php'));
    }

    public function test_the_cards_keep_the_client_when_a_favorite_changes(): void
    {
        Gate::shouldReceive('check')->andReturn(false);

        $refresh = fn (int|string $client): string => explode('"', explode('hx-get="', view('projects::partials.projectHubProjects', [
            'allProjects' => [],
            'currentClient' => $client,
        ])->render(), 2)[1], 2)[0];

        $this->assertStringEndsWith('/projects/projectHubProjects/get?client=12', $refresh(12));
        $this->assertStringEndsWith('/projects/projectHubProjects/get', $refresh(''));
    }

    /** The address can hold any number. A client the person has no project with isn't named or picked. */
    public function test_only_a_client_of_the_persons_own_projects_can_be_picked(): void
    {
        $own = [2 => ['id' => 2, 'name' => 'Oak & Co']];

        $this->app->instance(Clients::class, $this->make(Clients::class, ['getUserClients' => $own]));
        $this->app->instance(Tickets::class, $this->make(Tickets::class, [
            'getAllMilestonesOverview' => [],
            'getClientNameById' => 'Someone else',
        ]));
        $this->app->instance(Menu::class, $this->make(Menu::class, ['getProjectTypeAvatars' => []]));
        $this->app->instance(Projects::class, $this->make(Projects::class, [
            'getProjectHubData' => fn (int $userId, ?int $clientId = null): array => [
                'allProjects' => [],
                'clients' => $own,
                'currentClient' => $clientId ?? '',
                'currentClientName' => [2 => 'Oak & Co', 7 => 'Someone else'][$clientId] ?? '',
            ],
        ]));
        session(['userdata.id' => 1]);

        foreach ([[RoadmapAll::class, 0], [ShowMy::class, '']] as [$page, $all]) {
            $this->assertSame([2], $this->picked($page, '2'));
            $this->assertSame([$all], $this->picked($page, '7'), $page);
        }
    }

    /**
     * The client the page is shown for.
     *
     * @param  class-string  $page
     * @return array<int, int|string>
     */
    private function picked(string $page, string $client): array
    {
        $_GET['client'] = $client;
        $assigned = [];

        try {
            $tpl = $this->make(Template::class, [
                'assign' => function (string $name, mixed $value) use (&$assigned): void {
                    $assigned[$name] = $value;
                },
                'display' => new \Symfony\Component\HttpFoundation\Response,
            ]);
            (new $page(IncomingRequest::create('/'), $tpl, $this->createMock(Language::class)))->get([]);
        } finally {
            unset($_GET['client']);
        }

        $this->assertNotSame('Someone else', $assigned['currentClientName']);

        return [$assigned['currentClient']];
    }
}
