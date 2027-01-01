<?php

namespace Unit\app\Domain\Tickets\Templates;

use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Unit\TestCase;

/**
 * On phones Save and Save & Close stay at the bottom of the to-do window (mobile.css, .lt-save-bar),
 * also while the project, milestone and planned date below them are edited. Only someone who can save
 * gets that bar.
 */
final class TicketDetailsSaveBarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('BASE_URL')) {
            define('BASE_URL', 'http://localhost');
        }

        $plugins = $this->createMock(Plugins::class);
        $plugins->method('getEnabledPluginPaths')->willReturn([]);
        app()->instance(Plugins::class, $plugins);
        app()->instance(Gate::class, $this->createStub(Gate::class));
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));

        session(['currentProject' => 4, 'userdata.id' => 2]);
    }

    /** The classes around the Save button, for someone who holds only the permission given. */
    private function footerClasses(?int $ticketId, string $permission, ?int $project): string
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturnCallback(
            fn (string $asked, ?int $askedProject = null): bool => $asked === $permission && $askedProject === $project
        );
        app()->instance(PermissionService::class, $permissions);

        $ticket = new TicketModel;
        $ticket->id = $ticketId;
        $ticket->projectId = $ticketId === null ? null : 4;
        $ticket->type = 'task';
        $ticket->status = 3;

        $html = view('tickets::submodules.ticketDetails', [
            'tpl' => new class
            {
                public function __call(string $name, array $arguments): string
                {
                    return '';
                }
            },
            'ticket' => $ticket,
            'allAssignedprojects' => [['id' => 4, 'name' => 'Website refresh', 'type' => 'project']],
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

        $this->assertSame(1, preg_match('/<div class="(sticky-modal-footer[^"]*)"/', $html, $match));

        return $match[1];
    }

    public function test_someone_who_can_save_gets_the_bar(): void
    {
        $this->assertSame('sticky-modal-footer lt-save-bar', $this->footerClasses(137, 'tickets.edit', 4));
        $this->assertSame('sticky-modal-footer lt-save-bar', $this->footerClasses(null, 'tickets.create', null));
    }

    public function test_someone_who_may_only_view_or_comment_does_not(): void
    {
        $this->assertSame('sticky-modal-footer', $this->footerClasses(137, 'tickets.view', 4));
        $this->assertSame('sticky-modal-footer', $this->footerClasses(137, 'comments.create', 4));
    }

    public function test_only_phones_keep_the_bar_in_view(): void
    {
        $css = (string) file_get_contents(APP_ROOT.'/public/assets/css/components/mobile.css');
        $phones = strrpos($css, '@media (max-width: 767.98px)');
        $this->assertIsInt($phones);

        $this->assertMatchesRegularExpression('/\.lt-save-bar \{[^}]*position: sticky/', substr($css, $phones));
        $this->assertDoesNotMatchRegularExpression('/\.lt-save-bar[^{}\/]*\{/', substr($css, 0, $phones), 'tablets and computers keep the buttons where they were');
    }
}
