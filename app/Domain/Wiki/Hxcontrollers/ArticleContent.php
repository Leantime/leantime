<?php

declare(strict_types=1);

namespace Leantime\Domain\Wiki\Hxcontrollers;

use Leantime\Core\Auth\Permissions\RequiresPermission;
use Leantime\Core\Controller\HtmxController;
use Leantime\Core\Exceptions\AuthorizationException;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Permissions\WikiPermissions;
use Leantime\Domain\Wiki\Services\Wiki;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTMX Controller for inline wiki article content editing
 */
class ArticleContent extends HtmxController
{
    protected static string $view = 'wiki::partials.articleContent';

    private Wiki $wikiService;

    public function init(Wiki $wikiService): void
    {
        $this->wikiService = $wikiService;
    }

    /**
     * Save article content via HTMX (called on auto-save or blur).
     *
     * Gate defers (entityScoped) to the service: getEditableArticle() and updateArticle() both
     * authorize EDIT against the article's real project. An unknown id, another user's draft or
     * no edit rights is refused with a JSON error and nothing is written.
     */
    #[RequiresPermission(WikiPermissions::EDIT, entityScoped: true)]
    public function save(): Response
    {
        $articleId = (int) $this->incomingRequest->query->get('articleId', 0);
        $content = $this->incomingRequest->request->get('description');
        $title = $this->incomingRequest->request->get('title');
        $status = $this->incomingRequest->request->get('status');
        $icon = $this->incomingRequest->request->get('icon');
        $tags = $this->incomingRequest->request->get('tags');
        $milestoneId = $this->incomingRequest->request->get('milestoneId');
        $parent = $this->incomingRequest->request->get('parent');

        if (! $articleId) {
            return new Response('Article ID required', Response::HTTP_BAD_REQUEST);
        }

        // Load the article by its id from its own project, with edit rights checked there. Not
        // through the session project: another tab may have opened a different project, and the
        // save must still land on this article (never on another project's featured doc).
        try {
            $existingArticle = $this->wikiService->getEditableArticle($articleId);
        } catch (AuthorizationException) {
            return $this->saveFailed(403);
        }

        if (! $existingArticle) {
            return $this->saveFailed(404);
        }

        // Create article model with updated fields
        $article = new Article;
        $article->id = $articleId;
        $article->title = $title !== null ? $title : $existingArticle->title;
        $article->description = $content !== null ? $content : $existingArticle->description;
        $article->canvasId = $existingArticle->canvasId;
        $article->tags = $tags !== null ? $tags : $existingArticle->tags;
        $article->data = $icon !== null ? $icon : $existingArticle->data;
        $article->status = $status !== null ? $status : $existingArticle->status;
        $article->milestoneId = $milestoneId !== null ? (int) ($milestoneId !== '' ? $milestoneId : 0) : $existingArticle->milestoneId;
        $article->parent = $parent !== null ? $parent : $existingArticle->parent;
        $article->sortindex = $existingArticle->sortindex;

        if ($this->wikiService->updateArticle($article, $existingArticle)) {

            return new Response(json_encode([
                'success' => true,
                'message' => $this->language->__('label.wiki_saved'),
                'timestamp' => dtHelper()->userNow()->formatDateTimeForDb(),
                'title' => $article->title,
                'status' => $article->status,
            ], JSON_THROW_ON_ERROR), Response::HTTP_OK, ['Content-Type' => 'application/json']);
        }

        return $this->saveFailed(500);
    }

    /**
     * The editor's "not saved" answer: it shows its error mark and keeps the text.
     */
    private function saveFailed(int $status): Response
    {
        return new Response(json_encode([
            'success' => false,
            'message' => $this->language->__('notification.article_save_failed'),
        ], JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/json']);
    }

    /**
     * Create a new article and redirect to it.
     *
     * Gate defers (entityScoped) to the service's createArticle(), which authorizes CREATE against
     * the target wiki's project.
     */
    #[RequiresPermission(WikiPermissions::CREATE, entityScoped: true)]
    public function create(): Response
    {
        $currentWiki = session('currentWiki');
        if (! $currentWiki) {
            return new Response('No wiki selected', Response::HTTP_BAD_REQUEST);
        }

        // Create new article with defaults
        $article = new Article;
        $article->title = $this->language->__('search.untitled');
        $article->author = session('userdata.id');
        $article->canvasId = $currentWiki;
        $article->data = 'far fa-file-alt';
        $article->tags = '';
        $article->status = 'draft';
        $article->parent = 0;
        $article->description = '';

        $id = $this->wikiService->createArticle($article);

        if ($id) {
            $response = new Response('', Response::HTTP_OK);
            $response->headers->set('HX-Redirect', BASE_URL.'/wiki/show/'.$id);

            return $response;
        }

        return new Response($this->language->__('notification.article_create_failed'), Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}
