/**
 * The to-do window (tickets::submodules.todoWindow).
 *
 * Nothing typed or picked is saved before Save: the title, the description, the status and everything in Details
 * (chips use the adapter 'todo-draft', core/chips.js; the other fields are marked [data-todo-save-field] or
 * [data-todo-date]). Comments, logged time, files, subtasks and plugin parts save on their own, and only their
 * part of the window is replaced ([data-todo-section]), so what someone is typing elsewhere stays.
 * A new to-do is one form that is sent as a whole. Of a saved one, only what changed is sent.
 *
 * In the List view a to-do shows beside the list instead of in a pop-up (#ticketContent), and a second one can
 * open in a pop-up over it. So each has its own state.
 */
leantime.todoWindow = (function () {

    // The to-dos that are open, the front one last.
    var windows = [];

    /**
     * One open to-do.
     *
     * @param {HTMLElement} root   The .lt-todo-window.
     * @param {boolean}     beside True beside the list, false in a pop-up.
     */
    var todoWindow = function (root, beside) {

        var url = root.getAttribute('data-todo-url');
        var ticketId = root.getAttribute('data-todo-window');
        var isNew = ticketId === 'new';

        // The last saved title and description, to know what is unsaved.
        var saved = { headline: '', description: '' };
        // A new to-do's fields, and the fields of plugin forms, as they were when they were shown.
        var pluginForms = new WeakMap();
        var PLUGIN_FORMS = '[data-todo-plugins] form, .lt-todo-after-dates form';
        var uploader = null;

        var find = function (selector) {
            return root.querySelector(selector);
        };

        var all = function (selector) {
            return Array.prototype.slice.call(root.querySelectorAll(selector));
        };

        var isOpen = function () {
            return root.isConnected;
        };

        var growl = function (message, style) {
            jQuery.growl({ message: message, style: style || 'success' });
        };

        var translated = function (key) {
            return leantime.i18n.__(key);
        };

        var showError = function (error) {
            growl((error && error.message) || translated('short_notifications.not_saved'), 'error');
        };

        // --- Title and description ------------------------------------------------------------------

        var titleField = function () {
            return find('[data-todo-title]');
        };

        var editor = function () {
            var element = find('.lt-todo-description [data-tiptap-editor]');
            return element ? leantime.tiptapController.registry.get(element) : null;
        };

        var emptyHtml = function (html) {
            return html.replace(/<p>(<br[^>]*>)?<\/p>/g, '').trim() === '' ? '' : html;
        };

        var current = function (field) {
            if (field === 'headline') {
                return titleField() ? titleField().value.replace(/\s*[\r\n]+\s*/g, ' ').trim() : saved.headline;
            }
            return editor() ? emptyHtml(editor().getHTML()) : saved.description;
        };

        var isUnsaved = function (field) {
            return current(field) !== saved[field];
        };

        var fitTitle = function () {
            var field = titleField();
            if (field) {
                field.style.height = 'auto';
                field.style.height = field.scrollHeight + 'px';
            }
        };

        // --- Details --------------------------------------------------------------------------------

        var FIELDS = '[data-todo-save-field], .lt-tags > input[type="hidden"]';
        var CHIPS = '[data-lt-chip="todo-draft"]';

        var valueOf = function (field) {
            return field.multiple
                ? Array.prototype.map.call(field.selectedOptions, function (option) { return option.value; })
                : field.value.trim();
        };

        // What is stored in each field, to know what changed.
        var rememberFields = function (scope) {
            scope.querySelectorAll(FIELDS).forEach(function (field) {
                field.ltSaved = JSON.stringify(valueOf(field));
            });
            scope.querySelectorAll(CHIPS).forEach(function (chip) {
                chip.ltSaved = chip.getAttribute('data-current-value');
            });
            scope.querySelectorAll('[data-todo-date]').forEach(function (group) {
                group.ltSaved = dateValue(group);
            });
        };

        // --- Dates ----------------------------------------------------------------------------------

        var pad = function (number) {
            return ('0' + number).slice(-2);
        };

        // "2026-12-24" or "2026-12-24 17:00", '' without a date, null when the typed text is no date.
        function dateValue(group) {
            var input = group.querySelector('input[data-lt-datepicker]');
            var time = group.querySelector('input[type="time"]');
            if (input.value.trim() === '') {
                return '';
            }
            var date = null;
            try {
                date = jQuery.datepicker.parseDate(
                    jQuery(input).datepicker('option', 'dateFormat'),
                    input.value.trim(),
                    { dayNames: jQuery(input).datepicker('option', 'dayNames'), dayNamesShort: jQuery(input).datepicker('option', 'dayNamesShort'),
                        monthNames: jQuery(input).datepicker('option', 'monthNames'), monthNamesShort: jQuery(input).datepicker('option', 'monthNamesShort') }
                );
            } catch (error) {
                return null;
            }
            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + (time.value ? ' ' + time.value : '');
        }

        // The clock button shows while there is a date without a time.
        var showTimeControls = function (group) {
            var time = group.querySelector('input[type="time"]');
            var hasDate = group.querySelector('input[data-lt-datepicker]').value.trim() !== '';
            if (!hasDate) {
                time.value = '';
                time.hidden = true;
            }
            group.querySelector('[data-todo-add-time]').hidden = !hasDate || !time.hidden;
        };

        // --- What changed -----------------------------------------------------------------------------

        // Everything that isn't saved yet: the values to send, and how to mark each as saved.
        var changes = function () {
            var values = {};
            var marks = [];
            var add = function (name, value, mark) {
                values[name] = value;
                marks.push(mark);
            };
            ['headline', 'description'].filter(isUnsaved).forEach(function (name) {
                var value = current(name);
                add(name, value, function () { saved[name] = value; });
            });
            all(FIELDS).forEach(function (field) {
                var value = valueOf(field);
                var text = JSON.stringify(value);
                if (text !== field.ltSaved) {
                    add(field.name.replace('[]', ''), value, function () { field.ltSaved = text; });
                }
            });
            all(CHIPS).forEach(function (chip) {
                var value = chip.getAttribute('data-current-value');
                if (value !== chip.ltSaved) {
                    add(chip.getAttribute('data-field'), value, function () {
                        chip.ltSaved = value;
                        // The board behind the window and the timer follow a saved pick (ticketsController.js).
                        chip.dispatchEvent(new CustomEvent('lt:chip:changed', {
                            bubbles: true,
                            detail: { adapter: 'ticket', type: chip.getAttribute('data-chip-type'), field: chip.getAttribute('data-field'), entityId: ticketId, value: value, element: chip }
                        }));
                    });
                }
            });
            all('[data-todo-date]').forEach(function (group) {
                var value = dateValue(group);
                if (value !== group.ltSaved) {
                    var time = group.querySelector('input[type="time"]');
                    add(group.getAttribute('data-todo-date'), group.querySelector('input[data-lt-datepicker]').value.trim(), function () { group.ltSaved = value; });
                    values[time.name] = time.value;
                }
            });
            return { values: values, names: Object.keys(values), saved: function () { marks.forEach(function (mark) { mark(); }); } };
        };

        // --- Parts of the window --------------------------------------------------------------------

        var replaceSections = function (page, names) {
            names.forEach(function (name) {
                var part = '[data-todo-section="' + name + '"]';
                var old = find(part);
                var fresh = page.querySelector(part);
                if (!old || !fresh) {
                    return;
                }
                var node = document.importNode(fresh, true);
                var hadFocus = old.contains(document.activeElement);
                // Adding hours shows this part again: planned hours someone typed there aren't saved yet.
                var typed = name === 'hours' ? Array.prototype.filter.call(old.querySelectorAll(FIELDS), function (field) {
                    return JSON.stringify(valueOf(field)) !== field.ltSaved;
                }) : [];
                if (name === 'hours') {
                    // Rows someone opened with "Add Field" stay open.
                    node.hidden = node.hidden && old.hidden;
                }
                if (name === 'time' || name === 'logged') {
                    node.hidden = old.hidden;
                }
                leantime.selectController.destroyWithin(old);
                jQuery(old).replaceWith(node);
                leantime.initLoadedContent(node);
                setUp(node);
                typed.forEach(function (field) {
                    node.querySelector('[name="' + CSS.escape(field.name) + '"]').value = field.value;
                });
                if (hadFocus) {
                    node.setAttribute('tabindex', '-1');
                    node.focus({ preventScroll: true });
                }
            });
            // The links come back closed; what they open may still be open.
            all('[data-todo-section="hours"] [aria-controls]').forEach(function (link) {
                link.setAttribute('aria-expanded', find('#' + link.getAttribute('aria-controls')).hidden ? 'false' : 'true');
            });
        };

        var asPage = function (html) {
            return new DOMParser().parseFromString(html, 'text/html');
        };

        // Show the named parts as they are stored now. `may` is asked again when the answer is there.
        var refresh = function (names, may) {
            return jQuery.ajax({ url: url, type: 'get', dataType: 'html' }).then(function (html) {
                if (isOpen() && (!may || may())) {
                    replaceSections(asPage(html), names);
                }
            });
        };

        var refreshSubtasks = function () {
            var active = document.activeElement;
            var focused = active && active.closest('#ticketSubtasks')
                ? (active.id ? '#' + CSS.escape(active.id) : '[data-todo-subtask="' + active.getAttribute('data-todo-subtask') + '"]')
                : '';
            htmx.ajax('GET', leantime.appUrl + '/hx/tickets/subtasks/get/' + ticketId, { target: find('#ticketSubtasks'), swap: 'innerHTML' })
                .then(function () {
                    var again = focused && find('#ticketSubtasks ' + focused);
                    if (again) {
                        again.focus({ preventScroll: true });
                    }
                });
        };

        // Post to the to-do's own page and show the named parts of its answer. Resolves false when it was refused.
        var post = function (data, names) {
            return jQuery.ajax({ url: url, type: 'post', data: data, dataType: 'html' }).then(function (html) {
                var page = asPage(html);
                if (!page.querySelector('[data-todo-window]')) {
                    throw new Error(translated('short_notifications.not_saved'));
                }
                var refused = !!page.querySelector('script[data-lt-notification="error"]');
                page.querySelectorAll('script[data-lt-notification]').forEach(function (script) {
                    jQuery.globalEval(script.textContent);
                });
                if (!refused && isOpen()) {
                    replaceSections(page, names);
                }
                return !refused;
            }).catch(function (error) {
                showError(error instanceof Error ? error : null);
                return false;
            });
        };

        // --- Time -----------------------------------------------------------------------------------

        var toggleTime = function (show) {
            var panel = find('#todo-time');
            if (!panel) {
                return false;
            }
            panel.hidden = show === undefined ? !panel.hidden : !show;
            var toggle = find('[data-todo-toggle-time][aria-expanded]');
            toggle.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
            if (panel.hidden) {
                panel.querySelector('form').reset();
                toggle.focus();
            } else {
                openRow('hours');
                find('#hours').focus();
            }
            return true;
        };

        var toggleHours = function (link) {
            var panel = find('#todo-hours');
            panel.hidden = !panel.hidden;
            link.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
        };

        // "Add to Timesheet" in a comment's menu: the time form with that comment as its note.
        var openTimeForm = function (intro, commentId) {
            if (!isOpen() || !toggleTime(true)) {
                return false;
            }
            var comment = find('[id^="commentText-"][id$="-' + commentId + '"]');
            find('#todo-time-note').value = intro.trim() + (comment ? '\n' + comment.textContent.trim() : '');
            return true;
        };

        // --- Files ----------------------------------------------------------------------------------

        var setUpFiles = function (card) {
            var endpoint = card.getAttribute('data-todo-upload');
            if (uploader) {
                uploader.close();
                uploader = null;
            }
            if (!endpoint) {
                return;
            }
            uploader = new Uppy.Uppy({ autoProceed: true, restrictions: { maxFileSize: parseInt(card.getAttribute('data-todo-upload-max'), 10) || null } });
            uploader.use(Uppy.DropTarget, { target: card });
            uploader.use(Uppy.XHRUpload, { endpoint: endpoint, formData: true });
            uploader.use(Uppy.StatusBar, { target: card.querySelector('[data-todo-upload-progress]'), hideUploadButton: true });
            uploader.use(Uppy.Compressor);
            // Dropping a file works while the part is closed: open it to show how the upload goes.
            uploader.on('file-added', function () { toggleUpload(true); });
            var showProblem = function (message) {
                toggleUpload(true);
                card.querySelector('[data-todo-upload-error]').textContent = message;
            };
            uploader.on('restriction-failed', function (file, error) { showProblem(error.message || String(error)); });
            uploader.on('upload-error', function (file, error) { showProblem((error && error.message) || translated('notifications.file_upload_error')); });
            uploader.on('complete', function (result) {
                if (result.successful && result.successful.length) {
                    refresh(['files']);
                }
            });
        };

        var toggleUpload = function (show) {
            var area = find('#todo-upload');
            area.hidden = show === undefined ? !area.hidden : !show;
            find('[data-todo-toggle-upload]').setAttribute('aria-expanded', area.hidden ? 'false' : 'true');
            if (area.hidden && find('[data-todo-capture=""]:not([hidden])')) {
                // Nobody sees the camera any more, so it goes off.
                capture('');
            }
        };

        var addFiles = function (files) {
            Array.prototype.forEach.call(files, function (file) {
                try {
                    uploader.addFile({ name: file.name, type: file.type, data: file, source: 'Local' });
                } catch (error) {
                    find('[data-todo-upload-error]').textContent = error.message;
                }
            });
        };

        // Webcam or screen recording, in the files section. '' ends it.
        var capture = function (plugin) {
            ['Webcam', 'ScreenCapture'].forEach(function (name) {
                if (uploader.getPlugin(name)) {
                    uploader.removePlugin(uploader.getPlugin(name));
                }
            });
            if (plugin) {
                uploader.use(Uppy[plugin], { target: find('[data-todo-capture-area]') });
            }
            find('[data-todo-capture=""]').hidden = !plugin;
        };

        // --- Rows under "Add Field" -----------------------------------------------------------------

        // The link goes when there is nothing left to add.
        var showAdds = function () {
            var adds = find('[data-todo-adds]');
            if (adds) {
                adds.hidden = !adds.querySelector('[data-todo-add]:not([hidden]), .lt-todo-after-dates > *');
                // A to-do that repeats shows it: that is something it has, not something to add.
                if (adds.querySelector('[name="recurring[enabled]"][checked]')) {
                    adds.querySelector('details').open = true;
                }
            }
        };

        var openRow = function (name) {
            var row = find('[data-todo-row="' + name + '"]');
            var button = find('[data-todo-add="' + name + '"]');
            if (row) {
                row.hidden = false;
            }
            if (button) {
                button.hidden = true;
            }
            showAdds();
            return row;
        };

        // The opposite: empties the row and puts it back under "Add Field". What was stored goes with Save.
        var removeRow = function (button, byKeyboard) {
            var name = button.getAttribute('data-todo-remove');
            var row = find('[data-todo-row="' + name + '"]');
            var chip = row.querySelector(CHIPS);
            if (chip) {
                leantime.chipController.pick(chip, button);
            }
            row.querySelectorAll('select[data-lt-select]').forEach(function (select) {
                leantime.selectController.setValue(select, select.multiple ? [] : (name === 'type' ? 'task' : ''));
            });
            row.querySelectorAll('input[data-lt-datepicker], input[data-todo-save-field]').forEach(function (input) {
                input.value = '';
                jQuery(input).trigger('change');
            });
            if (name === 'hours' && find('#todo-time') && !find('#todo-time').hidden) {
                toggleTime(false);
            }
            row.hidden = true;
            find('[data-todo-add="' + name + '"]').hidden = false;
            showAdds();
            // The button is gone now. After a click with the mouse the outline around "Add Field" would look like a box.
            if (byKeyboard) {
                find('[data-todo-adds] summary').focus({ preventScroll: true });
            }
        };

        var openRowsPicker = function (row) {
            var select = row.querySelector('select[data-lt-select]');
            var control = row.querySelector('[data-toggle="dropdown"], input:not([type="hidden"]):not([hidden])');
            if (select && leantime.selectController.get(select)) {
                leantime.selectController.get(select).open();
            } else if (control && control.matches('[data-toggle="dropdown"]')) {
                control.focus();
                control.click();
            } else if (control) {
                control.focus();
            }
        };

        // --- Unsaved text ---------------------------------------------------------------------------

        var commentForm = function () {
            var section = find('[data-comments-section]');
            return section ? document.getElementById(section.getAttribute('data-comments-section')) : null;
        };

        var hasComment = function () {
            return !!commentForm() && leantime.commentsController.hasUnpostedText(commentForm());
        };

        var rememberPluginForms = function () {
            all(PLUGIN_FORMS).forEach(function (form) {
                pluginForms.set(form, jQuery(form).serialize());
            });
        };

        var changedPluginForms = function () {
            return all(PLUGIN_FORMS).filter(function (form) {
                return pluginForms.has(form) && pluginForms.get(form) !== jQuery(form).serialize();
            });
        };

        // Waits for something the page does on its own (a posted comment, a plugin's save).
        var until = function (done, failed) {
            return new Promise(function (resolve) {
                var tries = 0;
                var timer = setInterval(function () {
                    var ok = done();
                    if (ok || failed() || ++tries > 100) {
                        clearInterval(timer);
                        resolve(ok);
                    }
                }, 100);
            });
        };

        var postComment = function () {
            var section = find('[data-comments-section]');
            commentForm().requestSubmit();
            return until(function () { return !section.isConnected; }, function () { return section.getAttribute('aria-busy') !== 'true'; });
        };

        var savePluginForm = function (form) {
            if (!form.reportValidity()) {
                return Promise.resolve(false);
            }
            form.requestSubmit();
            return until(function () { return changedPluginForms().length === 0; }, function () { return false; });
        };

        // The to-do itself: everything that changed in one go.
        var saveTodo = function () {
            var changed = changes();
            if (!changed.names.length) {
                return Promise.resolve(true);
            }
            // updateTicket (not patchTicket): it also tells people who are @mentioned.
            return leantime.rpc('Tickets.Tickets.updateTicket', { values: Object.assign({ id: ticketId }, changed.values) })
                .then(function (result) {
                    if (result !== true) {
                        throw new Error(translated((result && result.msg) || 'short_notifications.not_saved'));
                    }
                    changed.saved();
                    find('[data-todo-title-text]').textContent = saved.headline;
                    if (changed.names.some(function (name) { return name !== 'headline' && name !== 'description'; })) {
                        showSaved('projectId' in changed.values);
                    }
                    return true;
                })
                .catch(function (error) {
                    showError(error);
                    return false;
                });
        };

        // Show Details as they are stored now: another project has its own people, statuses, milestones and sprints.
        // Unless someone is already changing the next thing.
        var showSaved = function (moved) {
            refresh(['crumb', 'status', 'timer', 'details'], function () {
                return !changes().names.length && !changedPluginForms().length;
            });
            if (moved) {
                refreshSubtasks();
            }
        };

        // A title is needed, and a date has to be one. Goes to the field that isn't right.
        var isComplete = function () {
            if (current('headline') === '') {
                titleField().focus();
                titleField().reportValidity();
                return false;
            }
            var wrong = all('[data-todo-date]').filter(function (group) { return dateValue(group) === null; })[0];
            if (wrong) {
                growl(root.getAttribute('data-todo-bad-date'), 'error');
                wrong.querySelector('input[data-lt-datepicker]').focus();
            }
            return !wrong;
        };

        // The window's Save: whatever isn't saved yet, one after the other. The to-do comes last, because its
        // answer shows Details again.
        var saveAll = function () {
            if (!isComplete()) {
                return Promise.resolve(false);
            }
            var steps = hasComment() ? [postComment] : [];
            changedPluginForms().forEach(function (form) {
                steps.push(function () { return savePluginForm(form); });
            });
            steps.push(saveTodo);
            return steps.reduce(function (before, step) {
                return before.then(function (ok) { return ok ? step() : false; });
            }, Promise.resolve(true)).then(function (ok) {
                if (ok) {
                    growl(translated('notifications.ticket_saved'));
                }
                return ok;
            });
        };

        // --- Set-up ---------------------------------------------------------------------------------

        // Plugins print a tab (<li><a href="#id">Name</a>) and its content (#id) in two events. Without tabs,
        // the name becomes the heading of its content.
        var namePlugins = function () {
            all('[data-todo-plugin-labels] a[href^="#"]').forEach(function (link) {
                var content = link.getAttribute('href').length > 1 ? find('[data-todo-plugins] ' + '[id="' + CSS.escape(link.getAttribute('href').slice(1)) + '"]') : null;
                if (!content) {
                    return;
                }
                var heading = document.createElement('h5');
                heading.className = 'lt-card-title';
                heading.textContent = link.textContent.trim();
                var icon = link.querySelector('i, .fa');
                if (icon) {
                    heading.prepend(icon.cloneNode(), ' ');
                }
                content.before(heading);
            });
        };

        // For the whole window and for every part that is replaced later.
        var setUp = function (scope) {
            rememberFields(scope);
            var files = scope.matches('[data-todo-upload]') ? scope : scope.querySelector('[data-todo-upload]');
            if (files) {
                setUpFiles(files);
            }
            if (scope.querySelector('[data-todo-plugins]')) {
                namePlugins();
            }
            if (scope.querySelector(PLUGIN_FORMS)) {
                rememberPluginForms();
            }
            showAdds();
        };

        var bind = function () {
            // jQuery's change: the date picker triggers it through jQuery, selects and typing natively.
            jQuery(root).on('change', function (event) {
                var field = event.target;
                if (field.closest('[data-todo-date]')) {
                    all('[data-todo-date]').forEach(showTimeControls);
                } else if (field.matches('[data-todo-subtask]')) {
                    leantime.rpc('Tickets.Tickets.' + (field.checked ? 'markTicketDone' : 'markTicketReopen'), { id: field.getAttribute('data-todo-subtask') })
                        .then(function (result) {
                            if (result === false) {
                                throw new Error(translated('short_notifications.status_update_error'));
                            }
                            growl(translated('short_notifications.status_updated'));
                            refreshSubtasks();
                        })
                        .catch(function (error) {
                            field.checked = !field.checked;
                            showError(error);
                        });
                } else if (field.matches('[data-todo-file-input]')) {
                    addFiles(field.files);
                    field.value = '';
                }
            });

            // The title wraps onto more lines when the window gets narrower.
            if (titleField()) {
                new ResizeObserver(fitTitle).observe(titleField().parentElement);
            }

            root.addEventListener('input', function (event) {
                if (event.target.matches('[data-todo-title]')) {
                    fitTitle();
                }
            });

            root.addEventListener('keydown', function (event) {
                // The title is one line that wraps: Enter saves it.
                if (event.target.matches('[data-todo-title]') && event.key === 'Enter' && !event.isComposing) {
                    event.preventDefault();
                    find('.saveTicketBtn').click();
                }
                // Adding: from the title straight on to the description. Status and Details come after.
                if (isNew && event.key === 'Tab' && !event.shiftKey && event.target.matches('[data-todo-title]') && editor()) {
                    event.preventDefault();
                    editor().view.focus();
                }
            });

            root.addEventListener('submit', function (event) {
                var form = event.target;
                if (form.matches('[data-todo-post]')) {
                    event.preventDefault();
                    var button = form.querySelector('[type="submit"]');
                    button.disabled = true;
                    post(jQuery(form).serialize(), form.getAttribute('data-todo-post').split(' ')).then(function (ok) {
                        button.disabled = false;
                        if (ok) {
                            toggleTime(false);
                        }
                    });
                }
            });

            root.addEventListener('click', function (event) {
                var hit = function (selector) { return event.target.closest(selector); };
                var target;
                if ((target = hit('[data-todo-save]'))) {
                    target.disabled = true;
                    var close = target.getAttribute('data-todo-save') === 'close';
                    saveAll().then(function (ok) {
                        target.disabled = false;
                        if (ok && close) {
                            leantime.modals.closeModal();
                        }
                    });
                } else if ((target = hit('.saveTicketBtn, [data-todo-close-after]')) && isNew) {
                    find('[data-todo-save-and-close]').value = target.matches('[data-todo-close-after]') ? '1' : '0';
                } else if ((target = hit('[data-todo-add]'))) {
                    var row = openRow(target.getAttribute('data-todo-add'));
                    // After this click, which would close the menu it opens.
                    setTimeout(function () { openRowsPicker(row); }, 0);
                } else if ((target = hit('[data-todo-remove]'))) {
                    removeRow(target, event.detail === 0);
                } else if ((target = hit('[data-todo-adds] summary'))) {
                    // At the end of the window the buttons would open below its edge.
                    setTimeout(function () { find('#todo-adds').scrollIntoView({ block: 'nearest' }); });
                } else if (hit('[data-todo-toggle-upload]')) {
                    toggleUpload();
                } else if ((target = hit('[data-todo-assign-me]'))) {
                    // The same as picking yourself in the list of people.
                    find('[data-todo-row="editor"] a[data-value="' + target.getAttribute('data-todo-assign-me') + '"]').click();
                } else if (hit('[data-todo-toggle-time]')) {
                    toggleTime();
                } else if ((target = hit('[data-todo-toggle-hours]'))) {
                    toggleHours(target);
                } else if ((target = hit('[data-todo-add-time]'))) {
                    var time = target.closest('[data-todo-date]').querySelector('input[type="time"]');
                    time.hidden = false;
                    target.hidden = true;
                    time.focus();
                } else if ((target = hit('[data-todo-show]'))) {
                    var shown = target.getAttribute('data-todo-show');
                    all('[data-todo-panel]').forEach(function (panel) {
                        panel.hidden = panel.getAttribute('data-todo-panel') !== shown;
                    });
                    if (shown === 'history') {
                        htmx.trigger(find('[data-todo-history]'), 'lt-todo-history');
                    }
                } else if (hit('[data-todo-add-file]')) {
                    find('[data-todo-file-input]').click();
                } else if ((target = hit('[data-todo-capture]'))) {
                    capture(target.getAttribute('data-todo-capture'));
                } else if ((target = hit('[data-todo-delete-file]'))) {
                    if (window.confirm(target.getAttribute('data-confirm'))) {
                        post({ delFile: target.getAttribute('data-todo-delete-file') }, ['files']);
                    }
                }
            });

            root.addEventListener('lt:chip:changed', function (event) {
                if (event.target.closest('#ticketSubtasks')) {
                    refreshSubtasks();
                } else if (event.detail.adapter === 'todo-draft' && event.detail.field === 'editorId') {
                    var assignMe = find('[data-todo-assign-me]');
                    if (assignMe) {
                        assignMe.hidden = event.detail.value === assignMe.getAttribute('data-todo-assign-me');
                        if (assignMe.hidden) {
                            find('[data-todo-row="editor"] .dropdown-toggle').focus();
                        }
                    }
                }
            });

            // A plugin's part was saved or loaded: what it shows now is the saved state.
            root.addEventListener('htmx:afterSettle', function (event) {
                if (event.target.closest('[data-todo-plugins], .lt-todo-after-dates')) {
                    rememberPluginForms();
                }
            });

            // A plugin's menu beside the dates (repeat) opens below the buttons, in the column. Show all of it when it
            // opens, and when a choice in it shows more fields.
            var showMenu = function (event) {
                if (event.target.closest('.lt-todo-after-dates')) {
                    requestAnimationFrame(function () {
                        var menu = find('.lt-todo-after-dates .open > .dropdown-menu');
                        if (menu) {
                            menu.scrollIntoView({ block: 'nearest' });
                        }
                    });
                }
            };
            // Switching repeat off saves at once, like the rows above. Switched on, it has settings to choose first.
            root.addEventListener('change', function (event) {
                var toggle = event.target;
                if (toggle.name === 'recurring[enabled]' && toggle.form && toggle.closest('.lt-todo-after-dates') && !toggle.checked && toggle.defaultChecked) {
                    toggle.form.requestSubmit();
                }
            });

            // Its Cancel puts back what was saved, so the window's Save doesn't save it after all.
            root.addEventListener('click', function (event) {
                var cancel = event.target.closest('.lt-todo-after-dates form [data-toggle="dropdown"]');
                if (cancel) {
                    var form = cancel.closest('form');
                    form.reset();
                    form.querySelector('input, select').dispatchEvent(new Event('change', { bubbles: true }));
                }
            }, true);
            // In the capture phase: the menu's own button keeps its clicks to itself.
            root.addEventListener('click', showMenu, true);
            root.addEventListener('change', showMenu);
        };

        // The page around it has set up its fields by now (modals.js, loadTicketToContainer). Doing it again would
        // load its parts twice.
        leantime.tiptapController.initEditors(root);
        leantime.commentsController.initReactions(root);

        saved.headline = isNew ? '' : current('headline');
        saved.description = current('description');
        setUp(root);
        fitTitle();
        bind();

        if (beside) {
            // Its space depends on the list, not on the screen: one column when that is narrow.
            new ResizeObserver(function () {
                root.classList.toggle('lt-todo-window--narrow', root.clientWidth <= 800);
            }).observe(root);
        }

        return {
            root: root,
            isNew: isNew,
            isOpen: isOpen,
            openTimeForm: openTimeForm,
            // A pick in a new to-do only fills in its form.
            fill: function (field, value) {
                find('input[type="hidden"][name="' + CSS.escape(field) + '"]').value = value;
            },
            end: function () {
                if (uploader) {
                    uploader.close();
                }
            }
        };
    };

    var openWindows = function () {
        windows = windows.filter(function (item) {
            if (!item.isOpen()) {
                item.end();
            }
            return item.isOpen();
        });
        return windows;
    };

    var front = function () {
        return openWindows()[windows.length - 1];
    };

    // Both have the same field ids, and labels and date pickers go by id. So the one behind a pop-up has none
    // until someone uses it again.
    var setIds = function (element, on) {
        var from = on ? 'data-todo-id' : 'id';
        element.querySelectorAll('[' + from + ']').forEach(function (node) {
            node.setAttribute(on ? 'id' : 'data-todo-id', node.getAttribute(from));
            node.removeAttribute(from);
        });
    };

    ['pointerover', 'pointerdown', 'focusin'].forEach(function (name) {
        document.addEventListener(name, function (event) {
            var item = event.target.closest && event.target.closest('.lt-todo-window--behind');
            if (item && front().root === item) {
                item.classList.remove('lt-todo-window--behind');
                setIds(item, true);
            }
        }, true);
    });

    /**
     * Sets up the to-do that was just shown. Called by its template.
     *
     * @return {HTMLElement|undefined} The to-do, or nothing when none is new.
     */
    var init = function () {
        openWindows();
        var root = Array.prototype.filter.call(document.querySelectorAll('.nyroModalCont .lt-todo-window, #ticketContent .lt-todo-window'), function (element) {
            return !windows.some(function (item) { return item.root === element; });
        })[0];
        if (!root) {
            return;
        }
        windows.forEach(function (item) {
            item.root.classList.add('lt-todo-window--behind');
            setIds(item.root, false);
        });

        windows.push(todoWindow(root, !root.closest('.nyroModalCont')));
        return root;
    };

    /**
     * Opens the time form with a comment as its note ("Add to Timesheet" in a comment's menu).
     *
     * @return {boolean} False when no to-do is open or it has no time form.
     */
    var openTimeForm = function (intro, commentId) {
        return !!front() && front().openTimeForm(intro, commentId);
    };

    // A pick that waits for Save. In a saved to-do, Save reads the chip itself.
    leantime.chipController.registerAdapter('todo-draft', function (chip, value) {
        if (chip.entityId === 'new') {
            openWindows().filter(function (item) { return item.isNew; })[0].fill(chip.field, value);
        }
        return { quiet: true };
    });

    return {
        init: init,
        openTimeForm: openTimeForm
    };
})();
