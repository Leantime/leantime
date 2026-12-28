leantime.commentsController = (function () {

    var enableCommenterForms = function () {

        // Show the "Add new comment" toggler that makeInputReadonly may have hidden
        jQuery("[class^='mainToggler']").show();

        // Keep per-comment reply/edit boxes (legacy .commentBox class) hidden;
        // they open on-demand via toggleCommentBoxes(). These boxes now live
        // outside .replies (so editing a comment with replies no longer jumps it
        // below them), so hide by the class itself rather than by .replies
        // containment. The "new comment" form uses commentBox-{hash} and is
        // unaffected.
        jQuery(".commentBox").hide();
        jQuery(".deleteComment, .replyButton").show();

        // Enable Tiptap editors in comment areas
        jQuery(".commentReply .tiptap-wrapper").each(function() {
            var editorEl = jQuery(this).find('.tiptap-editor')[0];
            if (editorEl && window.leantime && window.leantime.tiptapController) {
                var editor = leantime.tiptapController.registry.get(editorEl);
                if (editor) {
                    editor.setEditable(true);
                }
            }
        });
        jQuery(".commentReply .tiptap-toolbar").show();

        // Re-enable form controls in all comment areas (both legacy .commentBox
        // and hashed commentBox-{hash} containers) without changing visibility (#3194)
        jQuery(".commenterFields, .commentBox, [class*='commentBox-']")
            .find("input, textarea, button, select")
            .prop("readonly", false)
            .prop("disabled", false);

    };

    var initReactions = function (root) {

        if (!window.htmx) {
            return;
        }

        var scope = root || document;

        var processReaction = function (element) {
            // htmx changes attributes while a load request is in flight, so process() alone is not idempotent here.
            if (!element['htmx-internal-data']) {
                htmx.process(element);
            }
        };

        if (scope.matches && scope.matches('.comment-reactions[hx-get]')) {
            processReaction(scope);
        }

        scope.querySelectorAll('.comment-reactions[hx-get]').forEach(processReaction);

    };

    var toggleCommentBoxes = function (id) {


        if (id == 0) {
            jQuery('#mainToggler').hide();
        } else {
            jQuery('#mainToggler').show();
        }

        // Destroy existing Tiptap editors in comment boxes
        if (window.leantime && window.leantime.tiptapController && window.leantime.tiptapController.registry) {
            jQuery('.commentBox .tiptap-editor').each(function() {
                leantime.tiptapController.registry.destroy(this);
            });
        }
        jQuery('.commentBox .tiptap-wrapper').remove();
        jQuery('.commentBox textarea').remove();

        jQuery('.commentBox').hide('fast', function () {});

        jQuery('#comment' + id + ' .commentReply').prepend('<textarea rows="5" cols="75" name="text" class="tiptapSimple"></textarea>');
        if (window.leantime && window.leantime.tiptapController) {
            leantime.tiptapController.initSimpleEditor();
        }

        jQuery('#comment' + id + '').show('fast');
        jQuery('#father').val(id);

    };

    // Comments share a window or page with an item people may be editing (a to-do, an idea, a goal …).
    // Reloading it after a comment would drop those unsaved edits, so a comment form posts in the
    // background and only its [data-comments-section] is replaced with the one from the response.
    var commentsSectionOf = function (form) {
        var section = form.closest('[data-comments-section]');
        // Comments inside an item's form: their own form is printed outside it (commentForm.blade.php).
        Array.prototype.forEach.call(form.elements, function (field) {
            section = section || field.closest('[data-comments-section]');
        });

        return section;
    };

    var postedValue = function (data, name) {
        var field = data.find(function (entry) { return entry.name === name; });
        return field ? field.value : '';
    };

    var showCommentError = function (data) {
        var key = 'notifications.comment_create_error';
        if (postedValue(data, 'delComment')) {
            key = 'notifications.comment_deleted_error';
        } else if (postedValue(data, 'edit-comment-helper')) {
            key = 'notifications.comment_edit_error';
        }
        jQuery.growl({ message: leantime.i18n.__(key), style: 'error' });
    };

    var replaceCommentsSection = function (form, section, page, freshSection) {
        var hadFocus = section.contains(document.activeElement);
        var commentFormId = freshSection.getAttribute('data-comments-section');
        var newSection = document.importNode(freshSection, true);

        if (window.leantime.tiptapController) {
            leantime.tiptapController.registry.destroyWithin(section);
        }
        if (!section.contains(form)) {
            var freshForm = page.getElementById(commentFormId);
            if (freshForm) {
                jQuery(form).replaceWith(document.importNode(freshForm, true));
            }
        }
        jQuery(section).replaceWith(newSection);

        leantime.initLoadedContent(newSection);
        if (window.leantime.tiptapController) {
            leantime.tiptapController.initEditors(newSection);
        }

        var freshCount = page.querySelector('[data-comments-count]');
        if (freshCount) {
            jQuery('[data-comments-count]').text(freshCount.textContent);
        }

        // The button that had the focus is gone. Someone who moved on to another field keeps it.
        if (hadFocus) {
            newSection.setAttribute('tabindex', '-1');
            newSection.focus({ preventScroll: true });
        }
    };

    // A comment, reply or edit with text in it that was not posted yet.
    var hasUnpostedText = function (form) {
        return Array.prototype.some.call(form.elements, function (field) {
            var isBlank = field.name !== 'text' || field.value.replace(/<\/?(p|br)\b[^>]*>|&nbsp;|\s/g, '') === '';
            return !isBlank && field.value.trim() !== field.defaultValue.trim();
        });
    };

    // Saving the item reloads its window. When a comment is still in the box, it is posted first and
    // the save waits on the section (ltItemSave): it continues once the comment is stored.
    var continueItemSave = function (section) {
        var itemSave = section.ltItemSave;
        delete section.ltItemSave;
        if (itemSave && itemSave.form.isConnected) {
            itemSave.form.requestSubmit(itemSave.submitter);
        }
    };

    // The window stays open, so undo what the click left in the item form for a later save.
    var cancelItemSave = function (section) {
        if (section.ltItemSave) {
            var itemForm = jQuery(section.ltItemSave.form);
            itemForm.find('input[type="hidden"][name="saveAndCloseTicket"]').val('0');
            itemForm.find('input[type="hidden"][name="removeMilestone"]').remove();
            delete section.ltItemSave;
        }
    };

    var postComment = function (form, section) {
        if (section.getAttribute('aria-busy') === 'true') {
            return;
        }
        var data = jQuery(form).serializeArray();

        // Saving the item posts the comment without the browser's own check, e.g. for a question nobody
        // was picked for. Deleting another comment doesn't wait for a comment still being written.
        if (!postedValue(data, 'delComment') && !form.reportValidity()) {
            cancelItemSave(section);
            return;
        }
        section.setAttribute('aria-busy', 'true');

        // Keeps the section as it is, with the comment typed in it.
        var keepSection = function () {
            section.removeAttribute('aria-busy');
            jQuery(form).find('input[name="delComment"]').remove();
            cancelItemSave(section);
        };

        // Nothing was stored, or we can't tell (signed out, server error).
        var failed = function () {
            keepSection();
            showCommentError(data);
        };

        jQuery.ajax({ url: form.getAttribute('action'), type: 'post', data: data, dataType: 'html' })
            .done(function (html) {
                var page = new DOMParser().parseFromString(html, 'text/html');
                var freshSection = page.querySelector('[data-comments-section]');
                if (!freshSection) {
                    failed();
                    return;
                }

                // The app refused the comment (e.g. the edited comment was deleted elsewhere): the message
                // below says so. A refused delete has no typed text to keep, so it refreshes the list.
                if (page.querySelector('script[data-lt-notification="error"]') && !postedValue(data, 'delComment')) {
                    keepSection();
                } else if (section.isConnected) { // Gone when the window was closed in the meantime.
                    replaceCommentsSection(form, section, page, freshSection);
                }
                page.querySelectorAll('script[data-lt-notification]').forEach(function (script) {
                    jQuery.globalEval(script.textContent);
                });
                continueItemSave(section);
            })
            .fail(failed);
    };

    // In the capture phase, so the window's own form handling (which replaces the whole window) and
    // the to-do list's side pane never see it.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        var section;
        var commentForm = form;
        if ((form.getAttribute('id') || '').indexOf('commentForm-') === 0) {
            section = commentsSectionOf(form);
        } else {
            section = form.querySelector('[data-comments-section]');
            commentForm = section && document.getElementById(section.getAttribute('data-comments-section'));
            if (!commentForm || !hasUnpostedText(commentForm)) {
                return;
            }
            section.ltItemSave = { form: form, submitter: event.submitter };
        }
        if (!section) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        postComment(commentForm, section);
    }, true);

    // "This is a question" shows who it is for. Turned off, nobody is picked, so an ordinary comment posts.
    document.addEventListener('change', function (event) {
        if (!event.target.matches('[data-question-toggle]')) {
            return;
        }
        var isQuestion = event.target.checked;
        var person = event.target.closest('.lt-field-row').querySelector('[data-question-person]');
        var select = person.querySelector('select');
        person.hidden = !isQuestion;
        select.required = isQuestion;
        if (!isQuestion) {
            select.value = '';
        }
    });

    // Make public what you want to have public, everything else is private
    return {
        enableCommenterForms:enableCommenterForms,
        initReactions:initReactions,
        toggleCommentBoxes:toggleCommentBoxes
    };

})();
