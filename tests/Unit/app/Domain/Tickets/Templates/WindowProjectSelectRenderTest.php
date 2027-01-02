<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Unit\TestCase;

/**
 * A to-do or milestone open in a window on top of another project's page: the current (session)
 * project is not the item's project. The Project field must still select the item's own project,
 * or saving the window would move the item into the page's project. A new milestone starts in the
 * current project.
 */
final class WindowProjectSelectRenderTest extends TestCase
{
    private const ITEM_PROJECT = 4;

    private const SESSION_PROJECT = 5;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);

        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn(true);
        app()->instance(PermissionService::class, $permissions);

        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn(true);
        $gate->method('any')->willReturn(true);
        $gate->method('denies')->willReturn(false);
        app()->instance(Gate::class, $gate);

        // The comment list under the form reads the comments repository (the database).
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session(['currentProject' => self::SESSION_PROJECT, 'userdata.id' => 2]);
    }

    /**
     * The item's project is listed first, the session project after it: the browser selects the
     * last option marked selected, so a second "selected" on the session project would win.
     *
     * @return array<int, array<string, mixed>>
     */
    private function projects(): array
    {
        return [
            ['id' => self::ITEM_PROJECT, 'name' => 'Website refresh', 'type' => 'project'],
            ['id' => self::SESSION_PROJECT, 'name' => 'Spring menu launch', 'type' => 'project'],
        ];
    }

    /** @return list<string> The values of the selected options of the select named $name. */
    private function selected(string $html, string $selectId): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $select = $dom->getElementById($selectId);
        $this->assertInstanceOf(\DOMElement::class, $select, 'No #'.$selectId.' in the window.');

        $values = [];
        foreach ($select->getElementsByTagName('option') as $option) {
            if ($option->hasAttribute('selected')) {
                $values[] = $option->getAttribute('value');
            }
        }

        return $values;
    }

    private function milestone(?int $projectId): TicketModel
    {
        $milestone = new TicketModel;
        $milestone->id = $projectId === null ? null : 135;
        $milestone->projectId = $projectId;
        $milestone->type = 'milestone';
        $milestone->headline = 'Launch new homepage';
        $milestone->status = 3;

        return $milestone;
    }

    /** The legacy template helper; nothing it prints matters here. */
    private function tpl(): object
    {
        return new class
        {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };
    }

    private function renderMilestone(TicketModel $milestone): string
    {
        return view('tickets::milestoneDialog', [
            'tpl' => $this->tpl(),
            'milestone' => $milestone,
            'allAssignedprojects' => $this->projects(),
            'statusLabels' => [],
            'milestones' => [],
            'users' => [],
            'comments' => [],
        ])->render();
    }

    public function test_a_milestone_window_selects_the_milestones_own_project(): void
    {
        $html = $this->renderMilestone($this->milestone(self::ITEM_PROJECT));

        $this->assertSame([(string) self::ITEM_PROJECT], $this->selected($html, 'milestoneProject'));
    }

    public function test_a_new_milestone_selects_the_current_project(): void
    {
        $html = $this->renderMilestone($this->milestone(null));

        $this->assertSame([(string) self::SESSION_PROJECT], $this->selected($html, 'milestoneProject'));
    }

    public function test_a_todo_window_selects_the_todos_own_project(): void
    {
        $ticket = new TicketModel;
        $ticket->id = 137;
        $ticket->projectId = self::ITEM_PROJECT;
        $ticket->type = 'task';
        $ticket->headline = 'Write the new About page copy';
        $ticket->status = 3;

        $html = view('tickets::submodules.ticketDetails', [
            'tpl' => $this->tpl(),
            'ticket' => $ticket,
            'allAssignedprojects' => $this->projects(),
            'statusLabels' => [3 => ['name' => 'Draft']],
            'ticketTypes' => ['task'],
            'efforts' => [],
            'priorities' => [],
            'milestones' => [],
            'sprints' => [],
            'ticketParents' => [],
            'moreTicketParents' => false,
            'users' => [],
            'comments' => [],
        ])->render();

        $this->assertSame([(string) self::ITEM_PROJECT], $this->selected($html, 'ticket-project'));
    }
}
