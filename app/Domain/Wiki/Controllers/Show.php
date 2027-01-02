<?php

namespace Leantime\Domain\Wiki\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Comments\Services\Comments as CommentService;
use Leantime\Domain\Comments\Support\SavesCommentEdits;
use Leantime\Domain\Projects\Services\Projects as ProjectService;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Wiki\Permissions\WikiPermissions;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Symfony\Component\HttpFoundation\Response;

class Show extends Controller
{
    use SavesCommentEdits;

    private WikiService $wikiService;

    private CommentService $commentService;

    private TicketService $ticketService;

    private ProjectService $projectService;

    public function init(WikiService $wikiService, CommentService $commentService, TicketService $ticketService, ProjectService $projectService): void
    {
        $this->wikiService = $wikiService;
        $this->commentService = $commentService;
        $this->ticketService = $ticketService;
        $this->projectService = $projectService;
    }

    /**
     * Shows a doc, or the docs of the current project.
     *
     * /wiki/show/<id> opens that doc from its own project. Opened as a page from another project,
     * it switches to the doc's project first (see ProjectService::openForPageLoad()). A window or
     * background request never switches, so it gets "not found" for another project's doc.
     *
     * @throws BindingResolutionException
     */
    #[RequiresPermission(WikiPermissions::VIEW)]
    public function get(array $params): Response
    {
        // Special case: Setting wiki (active action), set wiki, headlines and current Article
        if (isset($_GET['setWiki'])) {

            $wikiId = (int) $_GET['setWiki'];

            return $this->setWikiAndRedirect($wikiId);

        }

        $currentArticle = '';

        if (isset($params['id'])) {

            // By id, from the doc's own project (not the session's), with a view check there. No
            // fallback to another doc, so nothing below runs against the project that was open.
            try {
                $currentArticle = $this->wikiService->getArticleById((int) $params['id']);
            } catch (AuthorizationException) {
                $currentArticle = false;
            }

            if ($currentArticle === false) {
                $this->wikiService->clearWikiCache();

                return Frontcontroller::redirect(BASE_URL.'/errors/error404');
            }

            $redirect = $this->projectService->openForPageLoad((int) $currentArticle->projectId, $this->incomingRequest);
            if ($redirect !== null) {
                return $redirect;
            }

            // Still another project's doc (a window or background request, or the switch didn't
            // happen). This page reads and saves the open project's docs, so it can't show the doc
            // here. The open project's docs stay as they were.
            if ((int) $currentArticle->projectId !== (int) session('currentProject')) {
                return Frontcontroller::redirect(BASE_URL.'/errors/error404');
            }

            session(['currentWiki' => $currentArticle->canvasId]);
            session(['lastArticle' => $currentArticle->id]);
        }

        // Get all project wikis, creates one if none exists
        $wikis = $this->wikiService->getAllProjectWikis(session('currentProject'));

        if (
            ! isset($params['id']) &&
            session()->exists('lastArticle') &&
            session('lastArticle') != '') {

            $currentArticle = $this->wikiService->setCurrentArticle(session('lastArticle'), session('usersettings.id'));

            if ($currentArticle) {
                return Frontcontroller::redirect(BASE_URL.'/wiki/show/'.$currentArticle->id);
            }

            // If neither session is set nor the params id we are coming in fresh. Grab the article from wiki if there is one
        } elseif (! isset($params['id'])) {

            // False is okay, just an empty wiki
            $success = $this->wikiService->setCurrentWiki(session('currentWiki'));
            if ($success === false) {

                // Try getting the first wiki
                $success = $this->wikiService->setCurrentWiki($wikis[0]->id);

                if ($success === false) {
                    $this->wikiService->clearWikiCache();

                    return Frontcontroller::redirect(BASE_URL.'/errors/error404');
                }
            }

            $defaultArticle = $this->wikiService->getDefaultArticleForWiki(session('currentWiki'), session('userdata.id'));
            if ($defaultArticle !== false) {
                session(['lastArticle' => $defaultArticle->id]);

                return Frontcontroller::redirect(BASE_URL.'/wiki/show/'.$defaultArticle->id);
            }
            // If not it's really just empty.

        }

        // At this point we should have a currentWiki. Even if non exist
        $wikiHeadlines = $this->wikiService->getAllWikiHeadlines(session('currentWiki'), session('userdata.id'));
        if (! $wikiHeadlines) {
            $wikiHeadlines = [];
        }

        // Get the actual wiki content
        $currentWiki = $this->wikiService->getWiki(session('currentWiki'));
        if (empty($currentWiki)) {
            $this->wikiService->clearWikiCache();

            // If we can't find a current wiki at this point something went wrong
            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        if (isset($currentArticle->id)) {
            $comment = $this->commentService->getComments('article', $currentArticle->id, 0);
        } else {
            $comment = [];
        }

        // Get all milestones for the project
        $allProjectMilestones = $this->ticketService->getAllMilestones([
            'sprint' => '',
            'type' => 'milestone',
            'currentProject' => session('currentProject'),
        ]);

        $this->tpl->assign('comments', $comment);
        $this->tpl->assign('numComments', count($comment));
        $this->tpl->assign('currentArticle', $currentArticle);
        $this->tpl->assign('currentWiki', $currentWiki);
        $this->tpl->assign('wikis', $wikis);
        $this->tpl->assign('wikiHeadlines', $wikiHeadlines);
        $this->tpl->assign('milestones', $allProjectMilestones);

        return $this->tpl->display('wiki.show');
    }

    /**
     * Deletes or adds a comment on an article. Commenting on an unknown id or on another user's
     * draft goes to the 404 page. Access is checked in the article's own project: here for the
     * article, in the comment service for the comment.
     *
     * @param  array  $params  Route params
     *
     * @throws BindingResolutionException
     */
    #[RequiresPermission(WikiPermissions::VIEW, entityScoped: true)]
    public function post(array $params): Response
    {
        $id = (int) ($_GET['id'] ?? 0);
        $currentArticle = false;

        if ($id > 0) {
            // By id, from the article's own project (not the session's): the comment and its
            // permission check belong to this article, even when another tab opened a different
            // project.
            try {
                $currentArticle = $this->wikiService->getArticleById($id);
            } catch (AuthorizationException) {
                // Handled below like an unknown id.
            }

            // Unknown id, another user's draft, or no access: no commenting, and no deleting
            // comments, on what the user cannot open.
            if ($currentArticle === false) {
                return Frontcontroller::redirect(BASE_URL.'/errors/error404');
            }
        } elseif (! can(WikiPermissions::VIEW, (int) session('currentProject') ?: null)) {
            throw new AuthorizationException;
        }

        // Delete comment (POST only: it changes data)
        if (isset($_POST['delComment'])) {
            if ($this->commentService->deleteComment((int) $_POST['delComment'])) {
                $this->tpl->setNotification($this->language->__('notifications.comment_deleted'), 'success', 'wikicomment_deleted');
            }

            return Frontcontroller::redirect(BASE_URL.'/wiki/show'.($id > 0 ? '/'.$id : ''));
        }

        if ($currentArticle !== false) {
            if (! $this->saveCommentEdit($_POST) && isset($_POST['comment'])) {
                if ($this->commentService->addComment($_POST, 'article', $id, $currentArticle)) {
                    $this->tpl->setNotification(
                        $this->language->__('notifications.comment_create_success'),
                        'success',
                        'wikicomment_created'
                    );
                } else {
                    $this->tpl->setNotification($this->language->__('notifications.comment_create_error'), 'error');
                }
            }

            return Frontcontroller::redirect(BASE_URL.'/wiki/show/'.$id);
        }

        return Frontcontroller::redirect(BASE_URL.'/wiki/show/');
    }

    /**
     * Opens a docs space (?setWiki=<id>) and its first doc.
     *
     * Opened as a page from another project, it switches to the space's project first, so the
     * space and its first doc are read there, not in the project that was open.
     */
    protected function setWikiAndRedirect($id): Response
    {

        // The space's own project. getWiki() checks view access there.
        $wiki = $this->wikiService->getWiki($id);

        if (empty($wiki)) {
            $this->wikiService->clearWikiCache();

            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        $redirect = $this->projectService->openForPageLoad((int) $wiki->projectId, $this->incomingRequest);
        if ($redirect !== null) {
            return $redirect;
        }

        // Still another project's space (a window, or the switch didn't happen): don't make it
        // the open project's space.
        if ((int) $wiki->projectId !== (int) session('currentProject')) {
            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        $this->wikiService->clearWikiCache();

        $success = $this->wikiService->setCurrentWiki($id);

        if ($success === false) {
            $this->wikiService->clearWikiCache();

            return Frontcontroller::redirect(BASE_URL.'/errors/error404');
        }

        $defaultArticle = $this->wikiService->getDefaultArticleForWiki($id, session('userdata.id'));
        if ($defaultArticle !== false) {
            session(['lastArticle' => $defaultArticle->id]);

            return Frontcontroller::redirect(BASE_URL.'/wiki/show/'.$defaultArticle->id);
        }

        return Frontcontroller::redirect(BASE_URL.'/wiki/show/');

    }
}
