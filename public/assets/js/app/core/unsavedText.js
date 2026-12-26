/**
 * Keeps the text of a new item when its dialog closes without saving, and puts it back the next time
 * the same person opens the same dialog in the same project.
 *
 * Opt in on the dialog's form:
 *  - data-lt-unsaved-text="{what}:{user id}:{project id}". The fields in FIELDS are kept.
 *  - data-lt-saved-marker: text that only the page of a saved item contains.
 *  - [data-lt-unsaved-notice] inside it shows when text came back, and the notice's
 *    [data-lt-unsaved-clear] empties the fields again.
 *
 * Only in this browser tab (sessionStorage): never sent to the server, gone when the tab closes, after
 * a save and on the sign-in page. Text the server put in the form is never replaced.
 *
 * Listed before core/modals.js in webpack.mix.js: a dialog that opens with the page must find the
 * filter below.
 */
(function () {

    var PREFIX = 'lt-unsaved-text:';
    var FIELDS = ['headline', 'description'];

    var storage = function (action) {
        try {
            return action(window.sessionStorage);
        } catch (e) {
            return null; // Storage is off or full: the dialog works as before, nothing is kept.
        }
    };

    var keyOf = function (form) {
        return PREFIX + form.getAttribute('data-lt-unsaved-text');
    };

    var fieldsOf = function (form) {
        return FIELDS.map(function (name) { return form.elements[name]; }).filter(Boolean);
    };

    // The editor's empty text is "<p></p>"; other fields hold plain text.
    var isEmpty = function (field) {
        var text = field.tagName === 'TEXTAREA' ? field.value.replace(/<\/?(p|br)\b[^>]*>|&nbsp;/g, '') : field.value;
        return text.trim() === '';
    };

    var forget = function (key) {
        storage(function (store) { store.removeItem(key); });
    };

    var kept = function (key) {
        return storage(function (store) { return store.getItem(key); });
    };

    var save = function (form) {
        var fields = fieldsOf(form);
        if (fields.every(isEmpty)) {
            forget(keyOf(form));
            return;
        }
        // As the server sent it: nothing typed.
        if (fields.every(function (field) { return field.value === field.defaultValue; })) {
            return;
        }
        var texts = {};
        fields.forEach(function (field) { texts[field.name] = field.value; });
        storage(function (store) { store.setItem(keyOf(form), JSON.stringify(texts)); });
    };

    var empty = function (form) {
        forget(keyOf(form));
        fieldsOf(form).forEach(function (field) { field.value = ''; });
        leantime.tiptapController.registry.getAll().forEach(function (entry) {
            if (form.contains(entry.element)) {
                entry.editor.commands.setContent('');
            }
        });
    };

    // Runs before the editor starts, which takes over the text of its <textarea>.
    var restore = function (form) {
        var texts = JSON.parse(kept(keyOf(form)));
        var fields = fieldsOf(form);
        if (!texts || !fields.every(isEmpty)) {
            return;
        }
        fields.forEach(function (field) { field.value = texts[field.name] || ''; });

        var notice = form.querySelector('[data-lt-unsaved-notice]');
        if (!notice) {
            return;
        }
        notice.hidden = false;
        notice.querySelector('[data-lt-unsaved-clear]').addEventListener('click', function () {
            empty(form);
            notice.hidden = true;
            fields[0].focus();
        });
    };

    var formIn = function (root) {
        return root ? root.querySelector('form[data-lt-unsaved-text]') : null;
    };

    var saveIn = function (dialog) {
        var form = formIn(dialog.elts.cont && dialog.elts.cont[0]);
        if (form) {
            save(form);
        }
    };

    jQuery(function () {
        jQuery.nmFilters({
            unsavedText: {
                is: function () { return true; },
                afterShowCont: function (dialog) {
                    var form = formIn(dialog.elts.cont[0]);
                    if (form) {
                        restore(form);
                    }
                },
                beforeClose: saveIn
            }
        });

        // Reloading or leaving the page with the dialog open.
        window.addEventListener('pagehide', function () {
            var form = formIn(document);
            if (form) {
                save(form);
            }
        });

        // Saving: the text is only forgotten once the answer shows the saved item. After an error it is
        // still there.
        jQuery(document).ajaxSend(function (event, xhr, settings) {
            var form = formIn(document);
            if (form && settings.type.toUpperCase() === 'POST' && settings.url === form.getAttribute('action')) {
                save(form);
                xhr.ltUnsaved = { form: form, text: kept(keyOf(form)) };
            }
        });
        jQuery(document).ajaxSuccess(function (event, xhr) {
            if (!xhr.ltUnsaved) {
                return;
            }
            var form = xhr.ltUnsaved.form;
            var html = xhr.responseText || '';
            var sameFormAgain = html.indexOf('data-lt-unsaved-text="' + form.getAttribute('data-lt-unsaved-text') + '"') > -1;
            var saved = !sameFormAgain && html.indexOf(form.getAttribute('data-lt-saved-marker')) > -1;
            // Text kept since then belongs to the next new item.
            if (saved && kept(keyOf(form)) === xhr.ltUnsaved.text) {
                forget(keyOf(form));
            }
        });

        // Signed out, by hand or after a time without activity: nothing stays behind for the next person.
        if (/\/auth\/login\b/.test(window.location.pathname)) {
            storage(function (store) {
                Object.keys(store).forEach(function (key) {
                    if (key.indexOf(PREFIX) === 0) {
                        store.removeItem(key);
                    }
                });
            });
        }
    });
})();
