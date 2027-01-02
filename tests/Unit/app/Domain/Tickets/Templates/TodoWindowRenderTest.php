<?php

namespace Unit\app\Domain\Tickets\Templates;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Access\Gate;
use Leantime\Core\Auth\Permissions\PermissionService;
use Leantime\Core\Modules\ProjectModules;
use Leantime\Core\Plugins\Plugins;
use Leantime\Domain\Comments\Repositories\Comments as CommentRepository;
use Leantime\Domain\Tickets\Models\Tickets as TicketModel;
use Unit\TestCase;

/**
 * The to-do window in its three states: a new to-do is one form that saves nothing before Save, an existing
 * one saves its details as they are picked and has no form around it, and without the right to edit there is
 * nothing to change.
 */
final class TodoWindowRenderTest extends TestCase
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
        app()->instance(CommentRepository::class, $this->createMock(CommentRepository::class));
        // Which features the project uses comes from the database.
        $modules = $this->createStub(ProjectModules::class);
        $modules->method('isEnabled')->willReturn(true);
        app()->instance(ProjectModules::class, $modules);

        session(['currentProject' => 4, 'userdata.id' => 2]);
    }

    private function window(?int $id, bool $mayEdit, string $description = '', float $logged = 0, string $assignedTo = ''): \DOMXPath
    {
        $permissions = $this->createMock(PermissionService::class);
        $permissions->method('currentUserCan')->willReturn($mayEdit);
        app()->instance(PermissionService::class, $permissions);
        $gate = $this->createStub(Gate::class);
        $gate->method('check')->willReturn($mayEdit);
        $gate->method('any')->willReturn($mayEdit);
        $gate->method('denies')->willReturn(! $mayEdit);
        app()->instance(Gate::class, $gate);

        $ticket = new TicketModel;
        $ticket->id = $id;
        $ticket->projectId = 4;
        $ticket->type = 'task';
        $ticket->headline = $id ? 'Tools & <b>staff</b> "quoted"' : '';
        $ticket->description = $description;
        $ticket->status = 3;
        $ticket->editorId = $assignedTo;
        $ticket->priority = $id ? '2' : '';
        $ticket->date = '2026-12-01 10:00:00';

        $html = view('tickets::submodules.todoWindow', [
            'tpl' => new class
            {
                public function __call(string $name, array $arguments): string
                {
                    return '';
                }
            },
            'ticket' => $ticket,
            'projectData' => ['id' => 4, 'name' => 'Website refresh'],
            'allAssignedprojects' => [['id' => 4, 'name' => 'Website refresh', 'type' => 'project']],
            'statusLabels' => [3 => ['name' => 'New', 'class' => 'label-info']],
            'ticketTypes' => ['task', 'story'],
            'efforts' => ['1' => 'XS'],
            'priorities' => ['1' => 'Critical', '2' => 'High'],
            'milestones' => [], 'sprints' => [], 'ticketParents' => [], 'moreTicketParents' => false,
            'users' => [['id' => 2, 'firstname' => 'Ada', 'lastname' => 'Park', 'profileId' => '', 'modified' => ''], ['id' => 7, 'firstname' => 'Ben', 'lastname' => 'Ortiz', 'profileId' => '', 'modified' => '']], 'comments' => [], 'files' => [], 'numComments' => 0, 'kind' => [], 'allTicketHours' => 0,
            'ticketHours' => [], 'hoursPerDay' => $logged > 0 ? [['date' => new CarbonImmutable('2026-12-01 10:00:00', 'UTC'), 'hours' => $logged]] : [], 'userHours' => 0, 'remainingHours' => 0, 'timesheetsAllHours' => $logged, 'timesheetValues' => ['kind' => '', 'date' => '2026-12-01 10:00:00', 'hours' => '', 'description' => ''],
        ])->render();

        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new \DOMXPath($dom);
    }

    private function assertCountOf(int $expected, \DOMXPath $window, string $query): void
    {
        $this->assertSame($expected, $window->query($query)->length, $query);
    }

    public function test_a_new_todo_is_one_form_and_nothing_saves_before_save(): void
    {
        $window = $this->window(null, true);

        $this->assertCountOf(1, $window, '//form[@data-todo-form]//textarea[@name="headline"]');
        $this->assertCountOf(1, $window, '//form[@data-todo-form]//textarea[@name="description"]');
        foreach (['status', 'priority', 'storypoints', 'editorId'] as $field) {
            $this->assertCountOf(1, $window, '//form[@data-todo-form]//input[@type="hidden"][@name="'.$field.'"]');
        }
        // Every pick only fills in the form.
        $this->assertCountOf(0, $window, '//*[@data-lt-chip][@data-lt-chip!="todo-draft"]');
        $this->assertGreaterThan(2, $window->query('//*[@data-lt-chip="todo-draft"]')->length);
        // Parts that need a saved to-do come later.
        $this->assertCountOf(0, $window, '//*[contains(@class, "lt-todo-subtasks") or contains(@class, "lt-todo-discussion") or contains(@class, "lt-todo-files")]');
    }

    public function test_an_existing_todo_waits_for_save(): void
    {
        $window = $this->window(137, true);

        $this->assertCountOf(0, $window, '//form[@data-todo-form]');
        $this->assertCountOf(0, $window, '//form//form');
        // The adapter 'ticket' saves a pick right away.
        $this->assertCountOf(0, $window, '//*[@data-lt-chip="ticket"]');
        $this->assertGreaterThan(2, $window->query('//*[@data-lt-chip="todo-draft"][@data-entity-id="137"]')->length);
        $this->assertSame('Tools & <b>staff</b> "quoted"', $window->query('//textarea[@data-todo-title]')->item(0)->textContent);
        $this->assertCountOf(2, $window, '//*[@data-todo-save]');
        $this->assertCountOf(3, $window, '//*[contains(@class, "lt-todo-subtasks") or contains(@class, "lt-todo-discussion") or contains(@class, "lt-todo-files")]');
    }

    public function test_every_field_under_add_field_can_be_taken_out_again(): void
    {
        foreach ([null, 137] as $id) {
            $window = $this->window($id, true);
            $adds = $window->query('//*[@id="todo-adds"]//*[@data-todo-add]');
            $this->assertSame(10, $adds->length);
            foreach ($adds as $add) {
                $row = $add->getAttribute('data-todo-add');
                $this->assertCountOf(1, $window, '//*[@data-todo-row="'.$row.'"]//button[@data-todo-remove="'.$row.'"]');
            }
            // Who, when and where always show.
            foreach (['editor', 'due', 'project'] as $row) {
                $this->assertCountOf(0, $window, '//*[@data-todo-row="'.$row.'"]//*[@data-todo-remove]');
            }
            // An emptied pick holds what an empty to-do holds: 0 for a milestone and a sprint, nothing for the others.
            foreach (['priority' => '', 'effort' => '', 'milestone' => '0', 'sprint' => '0'] as $row => $empty) {
                $button = $window->query('//button[@data-todo-remove="'.$row.'"]')->item(0);
                $this->assertTrue($button->hasAttribute('data-value'), $row);
                $this->assertSame($empty, $button->getAttribute('data-value'), $row);
                $this->assertNotSame('', $button->getAttribute('data-label'), $row);
            }
        }
        // Logged hours are entries of their own: taking out the row would hide them.
        $this->assertCountOf(0, $this->window(137, true, '', 2.5), '//*[@data-todo-remove="hours"]');
    }

    public function test_what_acts_as_a_button_is_the_shared_button(): void
    {
        foreach ([null, 137] as $id) {
            $window = $this->window($id, true, '', $id ? 2.5 : 0);
            $this->assertCountOf(0, $window, '//a[@role="button"][not(contains(@class, "dropdown-toggle"))]');
            foreach ($window->query('//button[contains(@class, "lt-todo-link")]') as $button) {
                $this->assertStringContainsString('btn-link', $button->getAttribute('class'));
                $this->assertSame('button', $button->getAttribute('type'));
            }
        }
    }

    public function test_every_part_has_a_title(): void
    {
        $window = $this->window(137, true);

        foreach (['lt-todo-description' => 'fa-align-left', 'lt-todo-files' => 'fa-paperclip', 'lt-todo-discussion' => 'fa-comments'] as $part => $icon) {
            $this->assertCountOf(1, $window, '//*[contains(@class, "'.$part.'")]//*[contains(@class, "lt-card-title")]/i[contains(@class, "'.$icon.'")]');
        }
    }

    public function test_add_field_folds_out_to_the_buttons(): void
    {
        foreach ([null, 137] as $id) {
            $window = $this->window($id, true);

            $this->assertCountOf(1, $window, $id ? '//*[@data-todo-adds]/details[not(@open)]/summary' : '//*[@data-todo-adds]/details[@open]/summary');
            // What plugins add stands under it, on a new to-do inside the form.
            $this->assertCountOf(1, $window, '//*[@data-todo-adds]/following-sibling::*[@data-todo-plugins]');
            $this->assertCountOf($id ? 0 : 1, $window, '//form//*[@data-todo-plugins]');
            $this->assertCountOf(1, $window, '//*[@data-todo-adds]/details//*[@id="todo-adds"][.//button[@data-todo-add]]');
        }
    }

    public function test_files_are_above_the_discussion(): void
    {
        $window = $this->window(137, true);

        $this->assertCountOf(1, $window, '//*[contains(@class, "lt-todo-files")]/following-sibling::*[contains(@class, "lt-todo-discussion")]');
        $this->assertCountOf(1, $window, '//button[@data-todo-toggle-upload][@aria-expanded="false"][@aria-controls="todo-upload"]');
        $this->assertCountOf(1, $window, '//*[@id="todo-upload"][@hidden]//*[@data-todo-add-file]');
    }

    public function test_without_the_right_to_edit_there_is_nothing_to_change(): void
    {
        $window = $this->window(137, false);

        foreach (['//textarea[@data-todo-title]', '//*[@data-todo-save]', '//*[@data-todo-add]', '//*[@data-todo-remove]', '//*[@data-todo-adds]', '//*[@data-todo-add-file]', '//i[contains(@class, "fa-pencil")]'] as $query) {
            $this->assertCountOf(0, $window, $query);
        }
        $this->assertSame('Tools & <b>staff</b> "quoted"', $window->query('//*[@data-todo-title-text]')->item(0)->textContent);
        $this->assertCountOf(0, $window, '//*[contains(@class, "lt-todo-description")]');
        $this->assertCountOf(1, $this->window(137, false, '<p>Words</p>'), '//*[contains(@class, "lt-todo-description")]');
        // A box says "click to write here", so only people who may write get one.
        $this->assertCountOf(1, $this->window(137, false, '<p>Words</p>'), '//*[contains(@class, "lt-editor-box--read")]');
        $this->assertCountOf(0, $this->window(137, true, '<p>Words</p>'), '//*[contains(@class, "lt-editor-box--read")]');
    }

    /** One click takes a to-do. The link is only there while someone else, or nobody, has it. */
    public function test_a_todo_can_be_taken_in_one_click(): void
    {
        foreach (['' => 0, '7' => 0, '2' => 1] as $assignedTo => $hidden) {
            $window = $this->window(137, true, '', 0, (string) $assignedTo);

            $this->assertCountOf(1, $window, '//button[@data-todo-assign-me="2"]');
            $this->assertCountOf($hidden, $window, '//button[@data-todo-assign-me][@hidden]');
            // It picks this entry of the list.
            $this->assertCountOf(1, $window, '//*[@data-todo-row="editor"]//a[@data-value="2"]');
        }
        $this->assertCountOf(0, $this->window(137, false), '//button[@data-todo-assign-me]');
    }

    /** Project and milestone are rows in Details, so the line above the title doesn't repeat them. */
    public function test_the_line_above_the_title_does_not_repeat_the_project(): void
    {
        foreach ([137, null] as $id) {
            $line = $this->window($id, true)->query('//*[@data-todo-section="crumb"]')->item(0)->textContent;

            $this->assertStringNotContainsString('Website refresh', $line);
            $this->assertSame($id !== null, str_contains($line, '#137'));
        }
    }

    /** Comments and history each have their own heading, and only the one that is shown has it visible. */
    public function test_the_heading_switches_with_comments_and_history(): void
    {
        $window = $this->window(137, true);

        $heading = '//*[contains(@class, "lt-todo-discussion")]//*[contains(@class, "lt-card-title")]';
        $this->assertCountOf(1, $window, $heading.'//*[@data-todo-panel="comments"][not(@hidden)]');
        $this->assertCountOf(1, $window, $heading.'//*[@data-todo-panel="history"][@hidden]');
    }

    /** What someone needs right now comes first, then where the to-do belongs. */
    public function test_details_start_with_who_when_and_how_important(): void
    {
        $rows = [];
        foreach ($this->window(137, true)->query('//*[@data-todo-row]') as $row) {
            $rows[] = $row->getAttribute('data-todo-row');
        }

        $this->assertSame(['editor', 'people', 'due', 'priority', 'planned', 'effort', 'hours', 'project', 'milestone', 'sprint', 'tags', 'related', 'type'], $rows);
    }

    /** Adding hours and seeing them open separately. Without hours there is no caret, because there is nothing to see. */
    public function test_hours_are_added_and_seen_separately(): void
    {
        foreach ([0 => 0, 2 => 1] as $logged => $links) {
            $window = $this->window(137, true, '', $logged);

            $this->assertCountOf(1, $window, '//button[@data-todo-toggle-time][@aria-controls="todo-time"]');
            $this->assertCountOf($links, $window, '//button[@data-todo-toggle-hours][@aria-controls="todo-hours"]');
            $this->assertCountOf(1, $window, '//li[@id="todo-time"][@hidden]//form');
            $this->assertCountOf(1, $window, '//li[@id="todo-hours"][@hidden]');
            $this->assertCountOf($links, $window, '//li[@id="todo-hours"]//ul/li');
        }
    }

    /** The button must send the to-do's id: without it the timer never starts. */
    public function test_the_timer_button_sends_the_todo(): void
    {
        foreach (['start' => false, 'stop' => ['id' => 137, 'since' => 1798000000]] as $action => $onTheClock) {
            $html = view('tickets::partials.todoWindowTimer', ['parentTicketId' => 137, 'onTheClock' => $onTheClock])->render();
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
            $button = $dom->getElementsByTagName('button')->item(0);

            $this->assertInstanceOf(\DOMElement::class, $button);
            $this->assertSame(['ticketId' => 137, 'action' => $action], json_decode($button->getAttribute('hx-vals'), true));
            $this->assertNotSame('', $button->getAttribute('aria-label'));
        }
    }

    /**
     * The List view shows a to-do beside the list, not in a pop-up. The window starts there too and keeps its own
     * saving.
     */
    public function test_the_window_also_works_beside_the_list(): void
    {
        $template = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Templates/submodules/todoWindow.blade.php');
        $window = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Js/todoWindow.js');
        $controller = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Js/ticketsController.js');
        $start = (int) strpos($controller, 'var loadTicketToContainer = function');
        $load = substr($controller, $start, (int) strpos($controller, 'var addCommentTimesheetContent', $start) - $start);

        $this->assertStringNotContainsString("'.nyroModalCont", $template, 'the template starts the window wherever it is shown');
        $this->assertStringContainsString("'.nyroModalCont .lt-todo-window, #ticketContent .lt-todo-window'", $window);
        $this->assertStringNotContainsString('"submit"', $load, 'the list does not take over the forms of the to-do');
    }

    /** Two to-dos can be open at once (List view and a pop-up), so subtasks load into the window they are in. */
    public function test_subtasks_load_into_their_own_window(): void
    {
        $subtasks = (string) file_get_contents(APP_ROOT.'/app/Domain/Tickets/Templates/partials/subtasks.blade.php');

        $this->assertSame(2, substr_count($subtasks, 'hx-target="closest #ticketSubtasks"'));
        $this->assertSame(2, substr_count($subtasks, 'hx-target='));
    }
}
