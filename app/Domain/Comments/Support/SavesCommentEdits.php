<?php

declare(strict_types=1);

namespace Leantime\Domain\Comments\Support;

use Illuminate\Contracts\Container\BindingResolutionException;
use Leantime\Core\Language;
use Leantime\Core\UI\Template;
use Leantime\Domain\Comments\Services\Comments as CommentService;

/**
 * For controllers whose page shows comments::submodules.generalComment. Its one form posts new
 * comments, replies and edits; an edit names the comment in "edit-comment-helper".
 *
 * @property Template $tpl
 * @property Language $language
 */
trait SavesCommentEdits
{
    /**
     * Saves the posted text to the comment being edited, and tells the person how it went. Call it
     * before adding a comment: an edit also carries the fields of a reply.
     *
     * @param  array<string, mixed>  $post  The posted fields.
     * @return bool True when the post was an edit (saved or refused), so no comment may be added.
     *
     * @throws BindingResolutionException
     */
    protected function saveCommentEdit(array $post): bool
    {
        $commentId = (int) ($post['edit-comment-helper'] ?? 0);
        if (! isset($post['comment']) || $commentId <= 0) {
            return false;
        }

        // The service checks that the comment is theirs, or that they may moderate its project.
        // An emptied editor sends "<p></p>"; a picture on its own is still a comment.
        $text = (string) ($post['text'] ?? '');
        $isBlank = preg_replace('/<\/?(p|br)\b[^>]*>|&nbsp;|\s|\x{00A0}/u', '', $text) === '';
        if (! $isBlank && app()->make(CommentService::class)->editComment(['text' => $text], $commentId)) {
            $this->tpl->setNotification($this->language->__('notifications.comment_edited_success'), 'success');
        } else {
            $this->tpl->setNotification($this->language->__('notifications.comment_edit_error'), 'error');
        }

        return true;
    }
}
