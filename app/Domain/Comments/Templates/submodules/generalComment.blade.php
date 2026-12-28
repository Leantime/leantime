@php
    // Repository is used downstream for getReplies(). Renamed from
    // $comments because the controller already assigns $comments to
    // the array of comments to render — overwriting it with the
    // repository object made the @foreach below iterate the object's
    // (empty) public properties instead of the array, so every
    // Discussion section came up empty regardless of how the comment
    // was added.
    $commentsRepo = app()->make(Leantime\Domain\Comments\Repositories\Comments::class);
    $formUrl = CURRENT_URL;
    $formHash = md5($formUrl);

    // Comments are authorized against the host entity's project. Hosts that know it pass
    // 'commentProjectId'; without it the session project applies.
    $commentProjectId = isset($commentProjectId) && is_numeric($commentProjectId) ? (int) $commentProjectId : null;
    // Hosts whose form post needs more than comment rights (e.g. the client page posts through
    // clients.edit) pass 'commentsWritable' => false so the list shows without write controls.
    $commentsWritable = ! isset($commentsWritable) || (bool) $commentsWritable;
    $canComment = $commentsWritable && can('comments.create', $commentProjectId);
    $canModerate = $commentsWritable && can('comments.moderate', $commentProjectId);

    // A host that renders the comments inside its own item <form> passes 'insideItemForm' => true
    // and prints comments::submodules.commentForm after its </form>. A <form> can't sit inside
    // another (the browser drops the inner one, so the comment fields would post with the item),
    // so the fields join the comment form through their form attribute instead.
    $insideItemForm = ! empty($insideItemForm);
    $commentFormId = 'commentForm-'.$formHash;
    $fieldForm = $insideItemForm ? $commentFormId : null;

    // Hosts whose comments can be a question for someone pass 'questionPeople' (Comments::questionPeople()).
    $questionPeople = $questionPeople ?? [];
@endphp

{{-- Posting a comment replaces only this section (commentsController.js), so unsaved edits to the item stay. --}}
<div data-comments-section="{{ $commentFormId }}">
@unless ($insideItemForm)
<form method="post" accept-charset="utf-8" action="{{ $formUrl }}" id="{{ $commentFormId }}" class="formModal">
@endunless

    @if ($canComment)
        <div class="mainToggler-{{ $formHash }}" id="">
            <div class="commentImage">
                <img src="{{ BASE_URL }}/api/users?profileImage={{ session('userdata.id') }}&v={{ format(session('userdata.modified'))->timestamp() }}" />
            </div>
            <div class="commentReply inactive">
                <a href="javascript:void(0);" onclick="toggleCommentBoxes(0, null, '{{ $formHash }}')">
                    {!! __('links.add_new_comment') !!}
                </a>
            </div>
        </div>

        <div id="comment-{{ $formHash }}-0" class="commentBox-{{ $formHash }} commenterFields" style="display:none;">
            <div class="commentImage">
                <img src="{{ BASE_URL }}/api/users?profileImage={{ session('userdata.id') }}&v={{ format(session('userdata.modified'))->timestamp() }}" />
            </div>
            <div class="commentReply">
                <textarea rows="5" cols="50" class="tiptapSimple" name="text" @if ($fieldForm) form="{{ $fieldForm }}" @endif></textarea>
                @if ($questionPeople !== [])
                    <div class="lt-field-row tw-mt-[10px]">
                        <x-global::forms.checkbox variant="toggle" data-question-toggle :form="$fieldForm">{{ __('label.this_is_a_question') }}</x-global::forms.checkbox>
                        <span data-question-person hidden>
                            <x-global::forms.label for="questionFor-{{ $formHash }}" class="tw-inline tw-font-normal tw-mr-[5px]">{{ __('label.question_for_person') }}</x-global::forms.label>
                            <x-global::forms.select name="questionFor" id="questionFor-{{ $formHash }}" :form="$fieldForm">
                                <option value="">{{ __('label.question_pick_person') }}</option>
                                @foreach ($questionPeople as $person)
                                    <option value="{{ $person['id'] }}">{{ trim($person['firstname'].' '.$person['lastname']) }}</option>
                                @endforeach
                            </x-global::forms.select>
                        </span>
                    </div>
                @endif
                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="comment" class="tw-ml-0" :form="$fieldForm ?: null" />
            </div>
            <input type="hidden" name="comment" class="commenterField" value="1" @if ($fieldForm) form="{{ $fieldForm }}" @endif/>
            <input type="hidden" name="father" class="commenterField" id="father-{{ $formHash }}" value="0" @if ($fieldForm) form="{{ $fieldForm }}" @endif/>
            <input type="hidden" name="edit-comment-helper" class="commenterField" id="edit-comment-helper-{{ $formHash }}" @if ($fieldForm) form="{{ $fieldForm }}" @endif/>
            <br/>
        </div>
    @endif

    <div id="comments-{{ $formHash }}">
        <div>
            @foreach ($comments as $row)
                <div class="clearall">
                    <div class="commentImage" id="comment-image-to-hide-on-edit-{{ $formHash }}-{{ $row['id'] }}">
                        <img src="{{ BASE_URL }}/api/users?profileImage={{ $row['userId'] }}&v={{ format($row['userModified'])->timestamp() }}"/>
                    </div>
                    <div class="commentMain">
                        <x-global::elements.card compact class="commentContent" id="comment-to-hide-on-edit-{{ $formHash }}-{{ $row['id'] }}">
                            <div class="right commentDate">
                                {!! sprintf(__('text.written_on'), format($row['date'])->date(), format($row['date'])->time()) !!}
                                    @php
                                        // Same rule as Comments::canModifyComment(): post comments, and either wrote it or moderate.
                                        $canModifyComment = $canComment
                                            && (($row['userId'] == session('userdata.id')) || $canModerate);
                                        // The time tab this link fills only exists where the ticket's project has Timesheets on.
                                        $canAddToTimesheet = isset($ticket->id) && can('timesheets.create')
                                            && app(\Leantime\Core\Modules\ProjectModules::class)->isEnabled('timesheets', (int) $ticket->projectId);
                                    @endphp
                                    @if ($canModifyComment || $canAddToTimesheet)
                                        <x-global::actions.dropdown style="float:right; margin-left:10px;">
                                            @if ($canModifyComment)
                                                <li><a href="javascript:void(0);" class="deleteComment" data-post-field="delComment" data-post-value="{{ $row['id'] }}" @if ($fieldForm) data-post-form="{{ $fieldForm }}" @endif>
                                                    <span class="fa fa-trash"></span> {!! __('links.delete') !!}
                                                </a></li>
                                                <li>
                                                    <a href="javascript:void(0);" onclick="toggleCommentBoxes({{ $row['id'] }}, null, '{{ $formHash }}', true)">
                                                        <span class="fa fa-edit"></span> {!! __('label.edit') !!}
                                                    </a>
                                                </li>
                                            @endif
                                            @if ($canAddToTimesheet)
                                                    <li><a href="javascript:void(0);" onclick="leantime.ticketsController.addCommentTimesheetContent({{ $row['id'] }}, {{ $ticket->id }});">{!! __('links.add_to_timesheets') !!}</a></li>
                                            @endif

                                        </x-global::actions.dropdown>
                                    @endif
                            </div>
                            @php
                                // Decisions, summaries and questions carry a pill next to the name; project update colours don't match a kind.
                                $commentKind = \Leantime\Domain\Comments\Enums\CommentKind::tryFrom((string) ($row['status'] ?? ''));
                            @endphp
                            <span class="name">
                                {!! sprintf(__('text.full_name'), $tpl->escape($row['firstname']), $tpl->escape($row['lastname'])) !!}
                                @if ($commentKind !== null)
                                    <x-global::elements.badge :tone="$commentKind->tone()" :icon="$commentKind->icon()" class="tw-ml-[5px]">{{ __($commentKind->labelKey()) }}</x-global::elements.badge>
                                @endif
                            </span>
                            <div class="text tiptap-content" id="commentText-{{ $formHash }}-{{ $row['id'] }}">
                                <div id="comment-text-to-hide-{{ $formHash }}-{{ $row['id'] }}">{!! $tpl->escapeMinimal($row['text']) !!}</div>
                            </div>
                        </x-global::elements.card>
                        <div class="commentLinks" id="comment-link-to-hide-on-edit-{{ $formHash }}-{{ $row['id'] }}">
                            @if ($canComment)
                                <a href="javascript:void(0);"
                                   onclick="toggleCommentBoxes({{ $row['id'] }}, null, '{{ $formHash }}')">
                                    <span class="fa fa-reply"></span> {!! __('links.reply') !!}
                                </a>
                            @endif
                            <span class="comment-reactions" id="reactions-{{ $row['id'] }}"
                                 hx-get="{{ BASE_URL }}/hx/comments/reactions/get?commentId={{ $row['id'] }}"
                                 hx-trigger="load"
                                 hx-swap="outerHTML">
                            </span>
                        </div>

                        {{-- Reply/edit box for the parent comment. Kept ABOVE the replies thread so
                             editing a comment that has replies opens the editor in place rather than
                             jumping below its replies. (#3319) --}}
                        <div style="display:none;" id="comment-{{ $formHash }}-{{ $row['id'] }}" class="commentBox">
                            <div class="commentImage">
                                <img src="{{ BASE_URL }}/api/users?profileImage={{ session('userdata.id') }}&v={{ format(session('userdata.modified'))->timestamp() }}"/>
                            </div>
                            <div class="commentReply">
                                <x-global::forms.button tag="input" inputType="submit" :labelText="__('links.reply')" name="comment" id="submit-reply-button" contentRole="primary" :form="$fieldForm" />
                                <x-global::forms.button tag="input" inputType="button" onclick="cancel({{ $row['id'] }}, '{{ $formHash }}')" :labelText="__('links.cancel')" contentRole="tertiary" />
                            </div>
                            <div class="clearall"></div>
                        </div>

                        <div class="replies">
                            @if ($commentsRepo->getReplies($row['id']))
                                @foreach ($commentsRepo->getReplies($row['id']) as $comment)
                                    <div>
                                        <div class="commentImage">
                                            <img src="{{ BASE_URL }}/api/users?profileImage={{ $comment['userId'] }}&v={{ format($comment['userModified'])->timestamp() }}"/>
                                        </div>
                                        <div class="commentMain">
                                            <x-global::elements.card compact class="commentContent">
                                                <div class="right commentDate">
                                                    {!! sprintf(__('text.written_on'), format($comment['date'])->date(), format($comment['date'])->time()) !!}
                                                </div>
                                                <span class="name">{!! sprintf(__('text.full_name'), $tpl->escape($comment['firstname']), $tpl->escape($comment['lastname'])) !!}</span>
                                                <div class="text tiptap-content" id="comment-text-to-hide-reply-{{ $formHash }}-{{ $comment['id'] }}">{!! $tpl->escapeMinimal($comment['text']) !!}</div>
                                            </x-global::elements.card>

                                            <div class="commentLinks">
                                                @if ($canComment)
                                                    <a href="javascript:void(0);"
                                                       onclick="toggleCommentBoxes({{ $row['id'] }}, null, '{{ $formHash }}')">
                                                        <span class="fa fa-reply"></span> {!! __('links.reply') !!}
                                                    </a>
                                                    @if ($comment['userId'] == session('userdata.id'))
                                                        <a href="javascript:void(0);"
                                                           class="deleteComment" data-post-field="delComment" data-post-value="{{ $comment['id'] }}" @if ($fieldForm) data-post-form="{{ $fieldForm }}" @endif>
                                                            <span class="fa fa-trash"></span> {!! __('links.delete') !!}
                                                        </a>
                                                        <a href="javascript:void(0);" onclick="toggleCommentBoxes({{ $row['id'] }}, {{ $comment['id'] }}, '{{ $formHash }}', true, true)">
                                                            <span class="fa fa-edit"></span> {!! __('label.edit') !!}
                                                        </a>
                                                    @endif
                                                @endif
                                                <span class="comment-reactions" id="reactions-{{ $comment['id'] }}"
                                                     hx-get="{{ BASE_URL }}/hx/comments/reactions/get?commentId={{ $comment['id'] }}"
                                                     hx-trigger="load"
                                                     hx-swap="outerHTML">
                                                </span>
                                            </div>
                                        </div>
                                        <div class="clearall"></div>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    <div class="clearall"></div>
@unless ($insideItemForm)
</form>
@endunless
</div>

<script type='text/javascript'>

    jQuery(document).ready(function() {
        if (window.leantime && window.leantime.tiptapController) {
            leantime.tiptapController.initSimpleEditor();
        }
    });

    function toggleCommentBoxes(id, commentId, formHash, editComment = false, isReply = false) {
        @if ($canComment)

            if (parseInt(id, 10) === 0) {
                jQuery(`.mainToggler-${formHash}`).hide();
            } else {
                jQuery(`.mainToggler-${formHash}`).show();
            }

            // One box at a time: the form posts a single text, for the box opened last.
            jQuery(`#comments-${formHash} .commentBox:has(textarea)`).each(function() {
                cancel(this.id.split('-').pop(), formHash);
            });
            jQuery(`#edit-comment-helper-${formHash}`).val(editComment ? (commentId || id) : '');
            // Only a new comment can be a question, so a reply or an edit doesn't post who was picked for one.
            jQuery(`#comment-${formHash}-0 [data-question-toggle]:checked`).trigger('click');

            if (editComment) {
                jQuery(`#comment-to-hide-on-edit-${formHash}-${id}`).hide();
                jQuery(`#comment-link-to-hide-on-edit-${formHash}-${id}`).hide();
                jQuery(`#comment-image-to-hide-on-edit-${formHash}-${id}`).hide();
                jQuery('#submit-reply-button').val('{{ __('buttons.save') }}');
            }

            // Destroy existing Tiptap editors before removing textareas
            jQuery(`.commentBox-${formHash}`).each(function() {
                var wrapper = jQuery(this).find('.tiptap-wrapper');
                if (wrapper.length && window.leantime && window.leantime.tiptapController) {
                    leantime.tiptapController.registry.destroyWithin(wrapper[0]);
                }
            });

            jQuery(`.commentBox-${formHash} textarea`).remove();
            jQuery(`.commentBox-${formHash} .tiptap-wrapper`).remove();
            jQuery(`.commentBox-${formHash}`).hide();

            // Create textarea with tiptapSimple class. When the comments sit inside an item's form, their
            // own form is printed outside it and the textarea joins it through the form attribute.
            var initialContent = editComment ? jQuery(`#comment-text-to-hide-${isReply ? 'reply-' : ''}${formHash}-${commentId || id}`).html() : '';
            var commentForm = document.getElementById(`commentForm-${formHash}`);
            var formAttribute = commentForm && !commentForm.contains(document.getElementById(`comment-${formHash}-${id}`)) ? ` form="commentForm-${formHash}"` : '';
            jQuery(`#comment-${formHash}-${id} .commentReply`).prepend(`<textarea rows="5" cols="75" name="text" id="editor_${formHash}-${id}" class="tiptapSimple"${formAttribute}>${initialContent}</textarea>`);

            // Initialize Tiptap editor
            if (window.leantime && window.leantime.tiptapController) {
                leantime.tiptapController.initSimpleEditor();
                // Focus the editor after a short delay to allow initialization
                setTimeout(function() {
                    var editorEl = document.querySelector(`#comment-${formHash}-${id} .tiptap-editor`);
                    if (editorEl) {
                        var editor = leantime.tiptapController.registry.get(editorEl);
                        if (editor) {
                            editor.commands.focus('end');
                        }
                    }
                }, 100);
            }

            jQuery(`#comment-${formHash}-${id}`).show();
            jQuery(`#father-${formHash}`).val(id);

        @endif
    }
    function cancel(id, formHash) {
        @if ($canComment)
            jQuery(`#comment-to-hide-on-edit-${formHash}-${id}`).show();
            jQuery(`.commentBox-${formHash} textarea`).remove();
            jQuery(`#comment-link-to-hide-on-edit-${formHash}-${id}`).show();
            jQuery(`#comment-image-to-hide-on-edit-${formHash}-${id}`).show();
            var box = document.getElementById(`comment-${formHash}-${id}`);
            if (window.leantime && window.leantime.tiptapController) {
                leantime.tiptapController.registry.destroyWithin(box);
            }
            jQuery(box).hide().find('textarea, .tiptap-wrapper').remove();
        @endif
    }

    jQuery(".confetti").click(function(){
        confetti({
            spread: 70,
            origin: { y: 1.2 },
        });
    });

    function respondToVisibility(element, callback) {
        var options = {
            root: document.documentElement,
        };

        var observer = new IntersectionObserver((entries, observer) => {
            entries.forEach(entry => {
                callback(entry.intersectionRatio > 0);
            });
        }, options);

        observer.observe(element);
    }

    // Reaction emoji picker - uses keys that map to the Reactions model
    var reactionOptions = [
        { key: 'like', emoji: '👍' },
        { key: 'love', emoji: '❤️' },
        { key: 'celebrate', emoji: '🎉' },
        { key: 'funny', emoji: '😄' },
        { key: 'interesting', emoji: '🤔' },
        { key: 'support', emoji: '💯' }
    ];
    var activeReactionPicker = null;

    function toggleReactionPicker(btn, commentId) {
        // Close any existing picker
        if (activeReactionPicker) {
            activeReactionPicker.remove();
            activeReactionPicker = null;
        }

        // Create picker element
        var picker = document.createElement('div');
        picker.className = 'reaction-emoji-picker show';
        picker.innerHTML = '<div class="reaction-emoji-picker__grid">' +
            reactionOptions.map(function(r) {
                return '<button type="button" class="reaction-emoji-picker__btn" ' +
                    'onclick="addReaction(\'' + r.key + '\', ' + commentId + ')">' +
                    r.emoji + '</button>';
            }).join('') +
        '</div>';

        // Position the picker near the button
        var btnRect = btn.getBoundingClientRect();
        picker.style.position = 'fixed';
        picker.style.left = btnRect.left + 'px';
        picker.style.top = (btnRect.bottom + 5) + 'px';

        document.body.appendChild(picker);
        activeReactionPicker = picker;

        // Close on click outside
        setTimeout(function() {
            document.addEventListener('click', closeReactionPicker);
        }, 0);
    }

    function closeReactionPicker(e) {
        if (activeReactionPicker && !activeReactionPicker.contains(e.target) && !e.target.classList.contains('add-reaction-btn')) {
            activeReactionPicker.remove();
            activeReactionPicker = null;
            document.removeEventListener('click', closeReactionPicker);
        }
    }

    function addReaction(reactionKey, commentId) {
        if (activeReactionPicker) {
            activeReactionPicker.remove();
            activeReactionPicker = null;
        }

        // Make HTMX request to toggle reaction
        htmx.ajax('POST', '{{ BASE_URL }}/hx/comments/reactions/toggle?commentId=' + commentId, {
            values: { reaction: reactionKey },
            target: '#reactions-' + commentId,
            swap: 'outerHTML'
        });
    }
</script>
