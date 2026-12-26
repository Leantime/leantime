leantime.pluginsController = (function () {
    'use strict';

    /*
     * Plugins > Manage: the license key boxes.
     *
     * The rows are htmx: installs run one at a time (hx-sync on the list) and every answer is the
     * row again. This says "Waiting" and "Installing", catches an empty box before anything is sent,
     * moves the focus with the row, and offers the first key for the other boxes ("Bought a
     * bundle?"). That key is only ever in the variable below: it isn't stored, and the server never
     * sends one back.
     */
    var firstKey = null;
    var isFirstInstall = true;
    var typedKeys = {};

    var keyBox = function (form) {
        return form.querySelector('input[name="license"]');
    };

    var emptyKeyForms = function () {
        return Array.prototype.filter.call(document.querySelectorAll('.plugin-available [data-plugin-key-form]'), function (form) {
            var box = keyBox(form);

            return box && box.value.trim() === '' && !form.closest('[data-plugin-key]').hasAttribute('data-state');
        });
    };

    var setState = function (form, state) {
        var wrapper = form.closest('[data-plugin-key]');
        var busy = wrapper ? wrapper.querySelector('[data-plugin-busy]') : null;
        if (!busy) {
            return;
        }

        if (state === null) {
            wrapper.removeAttribute('data-state');
        } else {
            wrapper.setAttribute('data-state', state);
        }
        busy.querySelector('[data-plugin-busy-text]').textContent = state === null ? '' : busy.getAttribute('data-' + state);
    };

    var showError = function (form, message) {
        var row = form.closest('[data-plugin-row]');
        var error = row ? row.querySelector('[data-plugin-error]') : null;
        if (error) {
            error.textContent = message;
        }

        // In an installed row the error sits with the key box, which may be closed.
        var keyArea = error ? error.closest('.plugin-key-box') : null;
        if (keyArea && message !== '') {
            keyArea.hidden = false;
            row.querySelector('details').open = true;
        }

        var box = keyBox(form);
        if (box) {
            if (message === '') {
                box.removeAttribute('aria-invalid');
            } else {
                box.setAttribute('aria-invalid', 'true');
                box.focus();
            }
        }
    };

    // Before htmx sees the submit (it listens on the form itself).
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches || !form.matches('[data-plugin-key-form]')) {
            return;
        }

        var box = keyBox(form);
        var isBusy = form.closest('[data-plugin-key]').hasAttribute('data-state');

        if (isBusy || (box && box.value.trim() === '')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (!isBusy) {
                showError(form, form.getAttribute('data-empty'));
            }

            return;
        }

        showError(form, '');
        setState(form, 'waiting');
        if (box && form.elements.identifier) {
            typedKeys[form.elements.identifier.value] = box.value;
        }
    }, true);

    document.addEventListener('htmx:beforeSend', function (event) {
        var form = event.detail.elt;
        if (form.matches && form.matches('[data-plugin-key-form]')) {
            setState(form, 'running');
        }
    });

    // The person was offered nothing yet, so the first answered question may bring the offer along.
    document.addEventListener('htmx:configRequest', function (event) {
        var question = event.detail.elt.closest ? event.detail.elt.closest('[data-plugin-installed]') : null;
        if (question && question.hasAttribute('data-first') && firstKey !== null && emptyKeyForms().length > 0) {
            event.detail.parameters.offerKey = 1;
        }
    });

    ['htmx:responseError', 'htmx:sendError', 'htmx:timeout'].forEach(function (name) {
        document.addEventListener(name, function (event) {
            var form = event.detail.elt;
            if (form.matches && form.matches('[data-plugin-key-form]')) {
                setState(form, null);
                showError(form, form.getAttribute('data-failed'));
            }

            // "More plugins" didn't come: say so, with a way to try again, in place of the loading lines.
            var list = form.closest ? form.closest('.plugin-available') : null;
            var failed = list ? list.querySelector('[data-plugin-load-failed]') : null;
            if (failed) {
                list.querySelector('[data-plugin-loading]').hidden = true;
                failed.hidden = false;
            }
        });
    });

    var withdrawOffer = function () {
        firstKey = null;
        document.querySelectorAll('[data-plugin-offer]').forEach(function (element) {
            element.remove();
        });
    };

    // A row that came back takes over the focus, unless the person is busy somewhere else.
    var focusRow = function (row) {
        if (document.activeElement && document.activeElement !== document.body && !row.contains(document.activeElement)) {
            return;
        }

        var error = row.querySelector('[data-plugin-error]');
        var target = row.querySelector('[data-plugin-focus]')
            || (error && error.textContent.trim() !== '' ? row.querySelector('[data-plugin-key-form] input[name="license"], [data-plugin-key-form] button') : null)
            || row.querySelector('summary');
        if (target) {
            target.focus();
        }
    };

    // Plugins > Manage opened at one plugin ("#plugin-acme_notes"): the cursor goes in its key box, or
    // an installed plugin's row opens.
    var goToRow = function (hash) {
        var id = hash.slice(1).toLowerCase();
        var row = id.indexOf('plugin-') === 0 ? Array.prototype.find.call(document.querySelectorAll('[data-plugin-row]'), function (element) {
            return element.id.toLowerCase() === id;
        }) : null;
        if (!row) {
            return;
        }

        var details = row.querySelector('details');
        if (details) {
            details.open = true;
        }
        row.scrollIntoView({ block: 'center' });
        var target = details ? row.querySelector('summary') : row.querySelector('[data-plugin-key-form] input[name="license"], [data-plugin-key-form] button');
        if (target) {
            target.focus({ preventScroll: true });
        }
    };

    window.addEventListener('hashchange', function () {
        var hash = window.location.hash;
        if (hash.indexOf('#plugin-') !== 0) {
            return;
        }

        // From the plugin's window, opened on this same page: closing it gives the focus back first.
        var hasWindow = document.querySelector('.nyroModalCont') !== null;
        if (hasWindow) {
            window.leantime.modals.closeModal();
        }
        setTimeout(goToRow, hasWindow ? 600 : 0, hash);
    });

    // Once turned on, a row asks for itself again to show where the plugin is. When the person has
    // opened the row or its menu by then, it stays as it is.
    document.addEventListener('htmx:beforeSwap', function (event) {
        var row = event.detail.elt;
        if (row.matches && row.matches('[data-plugin-row][hx-trigger="load"]') && row.querySelector('.open, details[open]')) {
            event.detail.shouldSwap = false;
        }
    });

    document.addEventListener('htmx:load', function (event) {
        var row = event.detail.elt;
        if (row.matches && row.matches('.plugin-available')) {
            goToRow(window.location.hash);

            return;
        }
        if (!row.matches || !row.matches('[data-plugin-row]')) {
            return;
        }

        // The marketplace identifier the row was installed with; empty for a folder someone copied in.
        var installed = row.getAttribute('data-plugin-installed');
        if (installed) {
            if (isFirstInstall) {
                firstKey = typedKeys[installed] || null;
                row.setAttribute('data-first', '');
            } else {
                // A second plugin with its own key: this isn't a bundle.
                withdrawOffer();
            }
            isFirstInstall = false;
            delete typedKeys[installed];
        }
        // A row asked for before the offer was used or withdrawn can still bring it back.
        if (firstKey === null) {
            withdrawOffer();
        }

        var form = row.querySelector('[data-plugin-key-form]');
        var error = row.querySelector('[data-plugin-error]');
        var box = form ? keyBox(form) : null;
        if (box && error) {
            // The box is the one from before the answer (hx-preserve), so it doesn't know yet.
            if (error.textContent.trim() !== '') {
                box.setAttribute('aria-invalid', 'true');
            } else {
                box.removeAttribute('aria-invalid');
            }
        }

        focusRow(row);
    });

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('[data-plugin-key-toggle]');
        if (toggle) {
            var box = document.getElementById(toggle.getAttribute('aria-controls'));
            box.hidden = !box.hidden;
            toggle.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
            if (!box.hidden) {
                box.querySelector('input[name="license"]').focus();
            }

            return;
        }

        if (event.target.closest('[data-plugin-use-key]') && firstKey !== null) {
            var forms = emptyKeyForms();
            forms.forEach(function (form) {
                keyBox(form).value = firstKey;
                showError(form, '');
            });
            withdrawOffer();
            if (forms.length > 0) {
                keyBox(forms[0]).focus();
            }
        }
    });

    return {};
})();
