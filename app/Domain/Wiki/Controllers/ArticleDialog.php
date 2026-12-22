<?php

namespace Leantime\Domain\Wiki\Controllers;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\Controller;
use Leantime\Core\Controller\Frontcontroller;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Core\Exceptions\ValidationException;
use Leantime\Domain\Tickets\Services\Tickets as TicketService;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Permissions\WikiPermissions;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Symfony\Component\HttpFoundation\Response;

class ArticleDialog extends Controller
{
    private WikiService $wikiService;

    private TicketService $ticketService;

    public function init(WikiService $wikiService, TicketService $ticketService): void
    {
        $this->wikiService = $wikiService;
        $this->ticketService = $ticketService;
    }

    /**
     * Shows the article dialog, empty for a new article. An existing article is read by its id
     * from its own project. An unknown id, another user's draft or an article the user can't view
     * goes to the 404 page.
     *
     * @param  array  $params  Route params (optional article id)
     *
     * @throws BindingResolutionException
     * @throws AuthorizationException For a new article, when the user may not view docs in the session's project.
     */
    #[RequiresPermission(WikiPermissions::VIEW, entityScoped: true)]
    public function get($params): Response
    {

        $article = app()->make(Article::class);
        $article->data = 'far fa-file-alt';

        // A new article goes into the session's notebook and project.
        $wikiId = session('currentWiki');
        $projectId = session('currentProject');

        if (isset($params['id'])) {
            // By id, from the article's own project: the window may be opened from a tab that
            // shows another project than the session's.
            $article = $this->findArticle((int) $params['id'], forEdit: false);

            // Unknown id, another user's draft, or no access.
            if ($article === false) {
                return Frontcontroller::redirect(BASE_URL.'/errors/error404');
            }

            // Its parent list and milestones come from its own notebook and project, so saving
            // the window keeps its parent and milestone.
            $wikiId = $article->canvasId;
            $projectId = $article->projectId;
        } else {
            $this->authorizeSessionProject();
        }

        if ($wikiId != '') {
            $wikiHeadlines = $this->wikiService->getAllWikiHeadlines($wikiId, session('userdata.id'));
        } else {
            $wikiHeadlines = [];
        }

        $allProjectMilestones = $this->ticketService->getAllMilestones(['sprint' => '', 'type' => 'milestone', 'currentProject' => $projectId]);
        $this->tpl->assign('milestones', $allProjectMilestones);
        $this->tpl->assign('wikiHeadlines', $wikiHeadlines);
        $this->tpl->assign('article', $article);

        return $this->tpl->displayPartial('wiki.articleDialog');
    }

    /**
     * Creates or updates an article. An existing one is loaded by its id with EDIT checked in its
     * own project; a new one needs VIEW in the session's project first, because it reads that
     * project's notebooks. The service's createArticle/updateArticle check CREATE/EDIT again
     * against the article's real project.
     *
     * @throws BindingResolutionException
     * @throws AuthorizationException For a new article, when the user may not view docs in the session's project.
     */
    #[RequiresPermission(WikiPermissions::VIEW, entityScoped: true)]
    public function post($params): Response
    {
        // Delete milestone relationship (POST only: it changes data)
        if (isset($_POST['removeMilestone']) === true && isset($_GET['id'])) {
            $article = $this->findArticle((int) $_GET['id'], forEdit: true);

            if (is_object($article)) {
                $article->milestoneId = '';

                if ($this->wikiService->updateArticle($article)) {
                    $this->tpl->setNotification($this->language->__('notifications.milestone_detached'), 'success', 'articlemilestone_unlinked');
                }
            }

            return Frontcontroller::redirect(BASE_URL.'/wiki/articleDialog/'.(int) $_GET['id']);
        }

        $article = app()->make(Article::class);

        if (isset($_GET['id'])) {
            $id = (int) $_GET['id'];
            $article = $this->findArticle($id, forEdit: true);

            // Unknown id, another user's draft, or no edit rights: nothing is written (not even
            // a new milestone).
            if ($article === false) {
                return Frontcontroller::redirect(BASE_URL.'/errors/error404');
            }

            $article->title = $params['title'];

            $article->data = $params['articleIcon'];
            $article->tags = $params['tags'];
            $article->status = $params['status'];
            $article->parent = $params['parent'];
            $article->description = $params['description'];
            $article->milestoneId = $params['milestoneId'] ?? $article->milestoneId;

            $milestoneError = null;
            if (isset($params['newMilestone']) && $params['newMilestone'] != '') {
                $params['headline'] = $params['newMilestone'];
                $params['tags'] = '#ccc';
                $params['editFrom'] = dtHelper()->userNow()->formatDateForUser();
                $params['editTo'] = dtHelper()->userNow()->addDays(7)->formatDateForUser();
                // The new milestone belongs to the article's project, not the session's.
                $params['projectId'] = $article->projectId;
                // Refused in a strategy or program (#4015): the doc still saves, and the error is shown.
                try {
                    $milestoneId = $this->ticketService->quickAddMilestone($params);
                } catch (ValidationException $e) {
                    $milestoneId = false;
                    $milestoneError = $e->getMessage();
                }
                if ($milestoneId !== false) {
                    $article->milestoneId = $milestoneId;
                }
            }

            if (isset($params['existingMilestone']) && $params['existingMilestone'] != '') {
                $article->milestoneId = $params['existingMilestone'];
            }

            $results = $this->wikiService->updateArticle($article);

            if ($results) {
                $this->tpl->setNotification('notification.article_updated_successfully', 'success', 'article_updated');
            }

            if ($milestoneError !== null) {
                $this->tpl->setNotification($milestoneError, 'error');
            }
        } else {
            // New
            $this->authorizeSessionProject();

            $article->title = $params['title'];
            $article->author = session('userdata.id');

            // Notes created from the "All Notes" grid have no active notebook, so
            // canvasId was empty and the note saved into nothing — it appeared not
            // to save. Fall back to the project's default notebook (auto-created by
            // getAllProjectWikis when none exist yet). (#3216)
            $canvasId = session('currentWiki');
            if (empty($canvasId)) {
                $projectWikis = $this->wikiService->getAllProjectWikis(session('currentProject'));
                if (! empty($projectWikis)) {
                    $canvasId = $projectWikis[0]->id;
                }
            }

            // If we still can't resolve a notebook, don't create an orphaned note
            // with an empty canvasId (the original #3216 failure mode) — surface an
            // error and send the user back to pick/create a notebook.
            if (empty($canvasId)) {
                $this->tpl->setNotification('notification.article_save_error_no_notebook', 'error');

                return Frontcontroller::redirect(BASE_URL.'/wiki/articleDialog/');
            }

            $article->canvasId = $canvasId;
            $article->data = $params['articleIcon'];
            $article->tags = $params['tags'];
            $article->status = $params['status'];
            $article->parent = $params['parent'];
            $article->description = $params['description'];

            $id = $this->wikiService->createArticle($article);

            if ($id) {
                $this->tpl->setNotification('notification.article_created_successfully', 'success', 'article_created');
            }
        }
        if (isset($params['saveAndCloseArticle']) === true && $params['saveAndCloseArticle'] == 1) {
            return Frontcontroller::redirect(BASE_URL.'/wiki/articleDialog/'.$id.'?closeModal=1');
        } else {
            return Frontcontroller::redirect(BASE_URL.'/wiki/articleDialog/'.$id);
        }
    }

    /**
     * A new article starts in the session's project, so docs must be viewable there.
     */
    private function authorizeSessionProject(): void
    {
        if (! can(WikiPermissions::VIEW, (int) session('currentProject') ?: null)) {
            throw new AuthorizationException;
        }
    }

    /**
     * The article with this id, read from its own project with access checked there (view, or
     * edit for a save). False when it doesn't exist, is another user's draft, or the user has no
     * access: the window answers all three with the 404 page, as it did before.
     */
    private function findArticle(int $id, bool $forEdit): Article|false
    {
        try {
            return $forEdit
                ? $this->wikiService->getEditableArticle($id)
                : $this->wikiService->getArticleById($id);
        } catch (AuthorizationException) {
            return false;
        }
    }
}
