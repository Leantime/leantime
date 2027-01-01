<?php

namespace Unit\app\Domain\Plugins\Hxcontrollers;

use Codeception\Test\Feature\Stub;
use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Plugins\Hxcontrollers\Manage;
use Leantime\Domain\Plugins\Models\InstalledPlugin;
use Leantime\Domain\Plugins\Models\MarketplacePlugin;
use Leantime\Domain\Plugins\Models\PluginProblem;
use Leantime\Domain\Plugins\Services\PluginList;
use Leantime\Domain\Plugins\Services\Plugins;
use Symfony\Component\HttpFoundation\Response;
use Unit\TestCase;

/**
 * When the answer of an install got lost, the page asks how it ended: installed, still at it, or not there.
 */
final class ManageInstalledTest extends TestCase
{
    use Stub;

    /** @var array<string, mixed> what the controller handed the template */
    private array $assigned = [];

    private function controller(IncomingRequest $request, array $service): Manage
    {
        $this->assigned = [];
        $listing = new MarketplacePlugin;
        $listing->identifier = 'acme_notes';
        $listing->name = 'Notes';

        $installed = new InstalledPlugin;
        $installed->id = 7;
        $installed->foldername = 'Notes';
        $installed->enabled = true;

        $controller = (new \ReflectionClass(Manage::class))->newInstanceWithoutConstructor();
        $controller->tpl = $this->make(Template::class, [
            'assign' => function (string $name, mixed $value): void {
                $this->assigned[$name] = $value;
            },
            'displayPartial' => fn (string $view) => new Response($view),
            'emptyResponse' => fn (int $code = 200) => new Response('', $code),
        ]);
        (new \ReflectionProperty($controller, 'incomingRequest'))->setValue($controller, $request);
        $controller->init(
            $this->make(Plugins::class, $service + ['isPluginFolderReadOnly' => false, 'showsStorePictures' => false, 'isBeingInstalled' => false, 'installedFolder' => null]),
            $this->make(PluginList::class, ['installed' => [$installed], 'listing' => $listing, 'find' => $installed])
        );

        return $controller;
    }

    private function ask(array $service): Response
    {
        return $this->controller(IncomingRequest::create('/hx/plugins/manage/installed?identifier=acme_notes'), $service)->installed();
    }

    public function test_an_installed_plugin_comes_back_as_its_row(): void
    {
        $this->assertStringEndsWith('installedRow', (string) $this->ask(['installedFolder' => 'Notes'])->getContent());
        $this->assertSame('Notes', $this->assigned['plugin']->foldername);
    }

    public function test_nothing_is_said_while_it_is_being_installed(): void
    {
        // Its files can be there already: not before the other request is done with it.
        $this->assertSame(Response::HTTP_NO_CONTENT, $this->ask(['isBeingInstalled' => true, 'installedFolder' => 'Notes'])->getStatusCode());
    }

    public function test_a_plugin_that_is_not_there_says_so_by_name(): void
    {
        $this->assertStringEndsWith('availableRow', (string) $this->ask([])->getContent());

        $problem = $this->assigned['problem'];
        $this->assertInstanceOf(PluginProblem::class, $problem);
        $this->assertSame('not_installed', $problem->problem);
        $this->assertSame("Notes wasn't installed. Please try installing it again.", $problem->message);
    }

    public function test_a_second_install_at_the_same_time_waits_for_the_first_one(): void
    {
        $install = fn (string $message): Response => $this->controller(
            IncomingRequest::create('/hx/plugins/manage/install', 'POST', ['identifier' => 'acme_notes', 'license' => 'MADE-UP-KEY-1234']),
            ['installWithKey' => fn () => throw new \RuntimeException($message)]
        )->install();

        $this->assertSame(Response::HTTP_NO_CONTENT, $install(__('notification.plugin_update_busy'))->getStatusCode());
        $this->assertStringEndsWith('availableRow', (string) $install('Something else')->getContent());
    }

    /** Its page can be from before someone turned the plugin on and off again. */
    public function test_turn_on_all_leaves_a_plugin_alone_that_was_turned_on_before(): void
    {
        $turnedOn = 0;
        $turnOn = function (array $posted, array $neverTurnedOn) use (&$turnedOn): int {
            $turnedOn = 0;
            $this->controller(IncomingRequest::create('/hx/plugins/manage/enable', 'POST', ['id' => '7'] + $posted), [
                'neverTurnedOn' => $neverTurnedOn,
                'enablePlugin' => function () use (&$turnedOn): bool {
                    $turnedOn++;

                    return true;
                },
            ])->enable();

            return $turnedOn;
        };

        $this->assertSame(0, $turnOn(['onlyNeverTurnedOn' => '1'], []), 'Turned off by someone since.');
        $this->assertSame(1, $turnOn(['onlyNeverTurnedOn' => '1'], [7]));
        $this->assertSame(1, $turnOn([], []), 'Its own button always works.');
    }
}
