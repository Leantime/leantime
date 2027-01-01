<?php

namespace Leantime\Domain\Tickets\Controllers;

use Leantime\Core\Controller\Controller;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Tickets\Services\TimelineViewSettings;

class Roadmap extends Controller
{
    private TicketService $ticketService;

    private TimelineViewSettings $timelineViewSettings;

    /**
     * init - initialize private variables
     */
    public function init(
        TicketService $ticketService,
        TimelineViewSettings $timelineViewSettings,
    ): void {
        $this->ticketService = $ticketService;
        $this->timelineViewSettings = $timelineViewSettings;

        session(['lastPage' => CURRENT_URL]);
        session(['lastMilestoneView' => 'timeline']);
        session(['lastFilterdMilestonesView' => CURRENT_URL]);
    }

    /**
     * get - handle get requests
     */
    public function get($params)
    {
        $projectId = (int) session('currentProject');
        $timelineView = $this->timelineViewSettings->getForCurrentUser($projectId);

        // Links saved before there were settings: they show everything, for this visit.
        if (isset($params['showTasks'])) {
            $timelineView = ['show' => TimelineViewSettings::SUBTASKS, 'chosen' => true] + $timelineView;
            unset($params['showTasks']);
        }

        // A type picked in the filter decides which rows there are. "milestone" is this view's own
        // default, so it counts as nothing picked and the settings decide.
        $typePicked = ! in_array($params['type'] ?? '', ['', 'milestone'], true);
        if (! $typePicked) {
            unset($params['type']);
        }

        // type=milestone stays in here whatever the settings show: the Calendar tab's link needs it.
        $template_assignments = $this->ticketService->getTicketTemplateAssignments(
            $this->ticketService->normalizeRoadmapParams($params),
            filterDefaults: $this->ticketService->normalizeRoadmapParams([]),
        );
        array_map([$this->tpl, 'assign'], array_keys($template_assignments), array_values($template_assignments));

        // Milestone pages list milestones, so their Type filter keeps "milestone".
        $this->tpl->assign('types', $this->ticketService->getTypeFilterOptions(milestoneView: true));

        // Without a milestone the page would be empty, although the project has to-dos. They show until
        // the person chooses; saved, so they don't disappear with the first milestone.
        $startWithTodos = ! $timelineView['chosen'] && ! $typePicked
            && $timelineView['show'] === TimelineViewSettings::MILESTONES
            && empty($template_assignments['milestones']);
        if ($startWithTodos) {
            $timelineView['show'] = TimelineViewSettings::TODOS;
        }

        if (! $typePicked && $timelineView['show'] !== TimelineViewSettings::MILESTONES) {
            $template_assignments['searchCriteria']['type'] = '';
            $this->tpl->assign('searchCriteria', $template_assignments['searchCriteria']);
        }

        $timelineTasks = $this->ticketService->getAllMilestones($template_assignments['searchCriteria'], 'standard');
        if ($startWithTodos && $timelineTasks !== []) {
            $this->timelineViewSettings->saveForCurrentUser($projectId, TimelineViewSettings::TODOS, $timelineView['finished'], $timelineView['lines'], false);
        }

        $timelineTasks = TimelineViewSettings::visibleRows($timelineTasks, $typePicked ? ['show' => TimelineViewSettings::SUBTASKS] + $timelineView : $timelineView, $template_assignments['allTicketStates']);
        $timelineTasks = $this->ticketService->getBulkMilestoneProgress($timelineTasks);

        $this->tpl->assign('timelineTasks', $timelineTasks);
        $this->tpl->assign('timelineView', $timelineView);

        return $this->tpl->display('tickets.roadmap');
    }

    /**
     * post - handle post requests
     */
    public function post($params)
    {

        $template_assignments = $this->ticketService->getTicketTemplateAssignments($params);
        array_map([$this->tpl, 'assign'], array_keys($template_assignments), array_values($template_assignments));
        // Milestone pages list milestones, so their Type filter keeps "milestone".
        $this->tpl->assign('types', $this->ticketService->getTypeFilterOptions(milestoneView: true));

        $allProjectMilestones = $this->ticketService->getAllMilestones($template_assignments['searchCriteria']);

        $this->tpl->assign('timelineTasks', $allProjectMilestones);

        return $this->tpl->display('tickets.roadmap');
    }
}
