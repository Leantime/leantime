leantime.pluginsController = (function () {
    'use strict';

    /*
     * Plugins > Manage: the license key boxes.
     *
     * The rows are htmx: installs run one at a time (hx-sync on the list) and every answer is the
     * row again. This says "Waiting" and "Installing", catches an empty box before anything is sent,
     * moves the focus with the row, and moves a plugin up under "Installed" once nothing is running.
     *
     * "Bought a bundle?" puts one key in the empty boxes, and its button sends every filled box through
     * that same queue. "Turn on all" presses "Turn on" in the rows that ask. Keys are only ever in the boxes and the variables below: they aren't stored, and
     * the server never sends one back.
     */
    var bundleKey = '';
    var run = { total: 0, notIncluded: [], left: [], failed: [], key: '', isStopped: false };
    var isListLoaded = false;
    var turning = { total: 0, left: [], failed: [], tries: 0, stop: '' };

    var keyBox = function (form) {
        return form.querySelector('input[name="license"]');
    };

    // As the server cleans it: spaces and invisible characters come along when a key is copied.
    var cleanKey = function (key) {
        return key.replace(/[\s\u00A0\u200B-\u200D\u2060\uFEFF]+/g, '');
    };

    // Plugins that can be installed with a key, and aren't being installed.
    var installForms = function () {
        return Array.prototype.filter.call(document.querySelectorAll('.plugin-available [data-plugin-key-form]'), function (form) {
            return form.elements.identifier && !form.closest('[data-plugin-key]').hasAttribute('data-state');
        });
    };

    var installForm = function (identifier) {
        var field = document.querySelector('.plugin-available [name="identifier"][value="' + CSS.escape(identifier) + '"]');

        return field === null ? null : field.form;
    };

    var filledForms = function () {
        return installForms().filter(function (form) {
            return cleanKey(keyBox(form).value) !== '';
        });
    };

    var bundle = function (part) {
        return document.querySelector('[data-plugin-bundle' + (part ? '-' + part : '') + ']');
    };

    // "Install all" doesn't say how many: the store doesn't tell which plugins are in a bundle. While it
    // runs it says where it is.
    var showBundle = function () {
        var button = bundle('install');
        if (!button) {
            return;
        }

        var count = filledForms().length;
        var isRunning = run.left.length > 0;
        if (!isRunning && isListLoaded) {
            // The box stays while the key has a use, or was refused. "12 of 12 installed" stays until the page is left.
            var isDone = run.total > 0 && run.key !== '' && run.failed.length === 0;
            var hasBox = !isDone && (installForms().length > 1 || run.failed.length > 0 || bundle('error').textContent !== '');
            bundle().hidden = !hasBox && run.total === 0;
            bundle().classList.toggle('plugin-bundle--done', !hasBox);
            bundle('form').hidden = bundle('where').hidden = !hasBox;
            var where = document.querySelector('[data-plugin-where]');
            if (where) {
                where.hidden = hasBox;
            }
        }
        button.setAttribute('aria-disabled', isRunning ? 'true' : 'false');
        // The rows that wait go with the key they were sent with.
        bundle('key').readOnly = isRunning;
        button.classList.toggle('btn-primary', isRunning || count > 0);
        button.classList.toggle('btn-default', !isRunning && count === 0);
        button.textContent = isRunning
            ? button.getAttribute('data-running').replace('%1$s', run.total - run.left.length + 1).replace('%2$s', run.total)
            : button.getAttribute('data-label');
    };

    var showBundleError = function (message) {
        var box = bundle('key');
        bundle('error').textContent = message;
        if (message === '') {
            box.removeAttribute('aria-invalid');
        } else {
            box.setAttribute('aria-invalid', 'true');
            box.focus();
        }
    };

    var nameOf = function (row) {
        return row.querySelector('.lt-list-item-title, .plugin-title-text > span').textContent.trim();
    };

    // "Custom Fields, Notes: why", a line for every reason. Each name goes to its row.
    var addReasons = function (element, rows) {
        var reasons = {};
        rows.forEach(function (row) {
            var error = row.querySelector('.lt-accordion-subtitle, [data-plugin-error]');
            var reason = error ? (error.firstElementChild || error).textContent.trim() : '';
            (reasons[reason] = reasons[reason] || []).push(row);
        });
        Object.keys(reasons).forEach(function (reason) {
            var line = document.createElement('div');
            line.className = 'plugin-error';
            reasons[reason].forEach(function (row, index) {
                var link = document.createElement('a');
                link.href = '#' + row.id;
                link.textContent = nameOf(row);
                line.append(index > 0 ? ', ' : '', link);
            });
            line.append(reason === '' ? '' : ': ' + reason);
            element.append(line);
        });
    };

    // "11 of 12 installed", and what is still missing with the reason. Its name goes to its row, which can
    // be far below. A plugin that is installed after all counts too.
    var showResult = function () {
        var done = bundle('done');
        var rows = [];
        run.failed = run.failed.filter(function (identifier) {
            var form = installForm(identifier);
            if (form === null) {
                return false;
            }

            rows.push(form.closest('[data-plugin-row]'));

            return true;
        });

        done.textContent = '';
        if (run.total === 0) {
            return;
        }

        done.append(done.getAttribute('data-text').replace('%1$s', run.total - run.notIncluded.length - run.failed.length).replace('%2$s', run.total - run.notIncluded.length));
        addReasons(done, rows);
    };

    // The empty boxes follow the bundle's box. A box with a key of its own keeps it.
    var fillBoxes = function () {
        var key = cleanKey(bundle('key').value);
        installForms().forEach(function (form) {
            var box = keyBox(form);
            if (cleanKey(box.value) === '' || (bundleKey !== '' && cleanKey(box.value) === bundleKey)) {
                box.value = key;
                showError(form, '');
            }
        });
        bundleKey = key;
        showBundleError('');
        run.total = 0;
        run.failed = [];
        showResult();
        showBundle();
    };

    var installFilled = function () {
        var forms = filledForms();
        if (run.left.length > 0) {
            return;
        }
        if (forms.length === 0) {
            showBundleError(bundle('key').getAttribute('data-empty'));

            return;
        }

        run = {
            total: forms.length,
            notIncluded: [],
            failed: [],
            key: bundleKey,
            isStopped: false,
            left: forms.map(function (form) {
                return form.elements.identifier.value;
            })
        };
        showBundleError('');
        bundle('done').textContent = '';
        forms.forEach(function (form) {
            form.requestSubmit();
        });
        showBundle();
    };

    var isInstalled = function (row) {
        return row.hasAttribute('data-plugin-installed') || row.querySelector('.plugin-installed') !== null;
    };

    // Up under "Installed", where a reload would show them too. Only when nothing runs, so rows don't
    // move under someone's hands, and what has the focus stays where it is on the screen.
    var moveInstalled = function () {
        var section = document.querySelector('[data-plugin-installed-section]');
        if (!section || run.left.length > 0 || document.querySelector('.plugin-available [data-plugin-key][data-state]')) {
            return;
        }

        var rows = Array.prototype.filter.call(document.querySelectorAll('.plugin-available [data-plugin-row]'), isInstalled);
        if (rows.length === 0) {
            return;
        }

        var active = document.activeElement;
        var before = active && active !== document.body ? active.getBoundingClientRect().top : null;
        var list = section.querySelector('[data-plugin-queue]');
        rows.forEach(function (row) {
            var next = Array.prototype.find.call(list.children, function (other) {
                return nameOf(other).toLowerCase().localeCompare(nameOf(row).toLowerCase(), undefined, { numeric: true }) > 0;
            });
            list.insertBefore(row, next || null);
        });
        section.hidden = false;
        var title = document.querySelector('[data-plugin-available-title]');
        title.textContent = title.getAttribute('data-more');
        showTurnOnAll();

        var available = document.querySelector('.plugin-available');
        // Not with a warning in it: the store that can't be reached, or a folder Leantime can't read.
        if (available.querySelector('[data-plugin-row]') === null && !available.hasAttribute('data-plugin-warning')) {
            available.hidden = true;
        }

        // Moving a row takes the focus away from it.
        if (before !== null && document.contains(active)) {
            active.focus({ preventScroll: true });
            window.scrollBy(0, active.getBoundingClientRect().top - before);
        }
    };

    // One plugin of "Install all" is answered. While it runs the focus stays on the button. After the
    // last one it goes to the result at the top, or to the key when the store doesn't know it.
    var answered = function (identifier) {
        var place = run.left.indexOf(identifier);
        if (place === -1) {
            return;
        }

        run.left.splice(place, 1);
        if (installForm(identifier) !== null && !run.isStopped && run.notIncluded.indexOf(identifier) === -1) {
            run.failed.push(identifier);
        }
        if (run.left.length > 0) {
            showBundle();

            return;
        }

        var active = document.activeElement;
        var hadFocus = !active || active === document.body || active === bundle('install');
        if (run.isStopped) {
            run.total = 0;
            run.failed = [];
        }
        moveInstalled();
        showResult();
        showBundle();
        showTurnOnAll();
        if (hadFocus) {
            var target = bundle(run.isStopped ? 'key' : 'done');
            target.focus({ preventScroll: true });
            target.scrollIntoView({ block: 'nearest' });
        }
    };

    /* "Turn on all": the plugins that ask "Turn it on now?", without the ones with a note about other people. */

    var part = function (name) {
        return document.querySelector('[data-plugin-turn-on-' + name + ']');
    };

    var askingRows = function (hasNote) {
        return Array.prototype.filter.call(document.querySelectorAll('[data-plugin-installed-section] [data-plugin-installed]'), function (row) {
            return (row.querySelector('[data-plugin-note]') !== null) === hasNote;
        });
    };

    var showTurnOnAll = function () {
        var button = part('all');
        if (!button) {
            return;
        }

        var isRunning = turning.left.length > 0;
        button.hidden = !isRunning && (askingRows(false).length < 2 || run.left.length > 0);
        button.setAttribute('aria-disabled', isRunning ? 'true' : 'false');
        button.textContent = isRunning
            ? button.getAttribute('data-running').replace('%1$s', turning.total - turning.left.length + 1).replace('%2$s', turning.total)
            : button.getAttribute('data-label');

        var alone = part('alone');
        var names = button.hidden && turning.total === 0 ? [] : askingRows(true).map(nameOf);
        alone.textContent = names.length === 0 ? '' : alone.getAttribute('data-text').replace('%s', names.join(', '));
    };

    // The next plugin starts when the row of the one before is back with that plugin loaded, so one that
    // breaks Leantime is noticed before another is turned on.
    var turnOnNext = function () {
        turning.tries = 0;
        var row = turning.left.length > 0 ? document.getElementById(turning.left[0]) : null;
        var button = row ? row.querySelector('[data-plugin-turn-on]') : null;
        if (button) {
            showTurnOnAll();
            button.click();
        } else if (turning.left.length > 0) {
            // Answered by hand in the meantime: "Not now" isn't a failure.
            if (row === null || row.querySelector('.plugin-state--on') === null) {
                turning.total--;
                turning.left.shift();
                turnOnNext();
            } else {
                turnedOn();
            }
        } else {
            endTurningOn();
        }
    };

    var turnedOn = function () {
        var id = turning.left.shift();
        var row = document.getElementById(id);
        if (row && row.querySelector('.plugin-state--on') === null) {
            turning.failed.push(id);
        }
        turnOnNext();
    };

    var endTurningOn = function () {
        var hadFocus = !document.activeElement || document.activeElement === document.body || document.activeElement === part('all');
        var done = part('done');
        var count = turning.total - turning.left.length - turning.failed.length;
        turning.left = [];
        done.textContent = done.getAttribute('data-text').replace('%1$s', count).replace('%2$s', turning.total);
        if (turning.stop !== '') {
            var line = document.createElement('div');
            line.className = 'plugin-error';
            line.textContent = turning.stop;
            done.append(line);
        }
        addReasons(done, turning.failed.map(function (id) {
            return document.getElementById(id);
        }));
        showTurnOnAll();
        if (hadFocus) {
            done.focus({ preventScroll: true });
            done.scrollIntoView({ block: 'nearest' });
        }
    };

    var stopTurningOn = function (row, message) {
        turning.stop = message.replace('%s', nameOf(row));
        endTurningOn();
    };

    document.addEventListener('htmx:afterRequest', function (event) {
        var config = event.detail.requestConfig;
        var row = config && turning.left.length > 0 ? config.elt.closest('[data-plugin-row]') : null;
        if (!row || row.id !== turning.left[0]) {
            return;
        }

        var isOk = event.detail.successful === true;
        // Its row is on the page a moment later.
        setTimeout(function () {
            var now = document.getElementById(row.id);
            if (turning.left[0] !== row.id) {
                return;
            }
            if (!now) {
                // Deleted in another window.
                turnOnNext();

                return;
            }
            if (!isOk && event.detail.xhr.status === 0) {
                stopTurningOn(now, '%s: ' + part('done').getAttribute('data-failed'));
            } else if (config.verb === 'post') {
                if (!isOk) {
                    stopTurningOn(now, part('done').getAttribute('data-broke'));
                } else if (!now.hasAttribute('hx-trigger')) {
                    turnedOn();
                }
            } else if (isOk && turning.tries === 0) {
                turnedOn();
            } else if (!isOk && ++turning.tries <= 5) {
                // After five errors Leantime turns a plugin off by itself. The row that comes back then says so.
                window.htmx.ajax('GET', now.getAttribute('hx-get'), { source: now, target: now, swap: 'outerHTML' });
            } else {
                stopTurningOn(now, part('done').getAttribute('data-broke'));
            }
        }, 50);
    });

    // What a refused key means for the other boxes that hold the same bundle's key.
    var readRefusal = function (form, error) {
        var problem = error.getAttribute('data-problem');
        if (run.left.indexOf(form.elements.identifier.value) === -1 || run.key === '' || cleanKey(keyBox(form).value) !== run.key) {
            return;
        }

        if (problem === 'not_in_bundle') {
            // Nothing is wrong with the key: this plugin just isn't part of it, so it doesn't count.
            run.notIncluded.push(form.elements.identifier.value);
            keyBox(form).value = '';
        } else if (problem === 'license_key_unknown' || problem === 'plan_ended') {
            // The answer would be the same for every plugin, so it is asked once and said once.
            run.isStopped = true;
            bundle('error').textContent = error.firstElementChild.textContent;
            bundle('key').setAttribute('aria-invalid', 'true');
            error.textContent = '';
        }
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
        // A dozen rows that start waiting at once would be read out one by one.
        busy.setAttribute('aria-live', state === 'waiting' && run.left.length > 0 ? 'off' : 'polite');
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
                if (run.left.length === 0) {
                    box.focus();
                }
            }
        }
    };

    // Before htmx sees the submit (it listens on the form itself).
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (form.matches && form.matches('[data-plugin-bundle-form]')) {
            event.preventDefault();
            installFilled();

            return;
        }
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
        showBundle();
    }, true);

    // Enter in the bundle's box goes to the button: nothing installs before someone has seen the rows.
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target === bundle('key') && filledForms().length > 0) {
            event.preventDefault();
            bundle('install').focus();
        }
    });

    document.addEventListener('input', function (event) {
        if (event.target === bundle('key')) {
            fillBoxes();
        } else if (event.target.matches && event.target.matches('.plugin-available input[name="license"]')) {
            showBundle();
        }
    });

    // The bundle's key was refused: the plugins that wait with the same key aren't asked for any more.
    document.addEventListener('htmx:beforeRequest', function (event) {
        var form = event.detail.elt;
        if (!run.isStopped || !form.matches || !form.matches('[data-plugin-key-form]') || !form.elements.identifier
            || run.left.indexOf(form.elements.identifier.value) === -1 || cleanKey(keyBox(form).value) !== run.key) {
            return;
        }

        event.preventDefault();
        setState(form, null);
        setTimeout(answered, 50, form.elements.identifier.value);
    });

    document.addEventListener('htmx:beforeSend', function (event) {
        var form = event.detail.elt;
        if (form.matches && form.matches('[data-plugin-key-form]')) {
            setState(form, 'running');
        }
    });

    // Every request ends here, also one without an answer. Its row is on the page a moment later.
    document.addEventListener('htmx:afterRequest', function (event) {
        var form = event.detail.requestConfig ? event.detail.requestConfig.elt : event.detail.elt;
        if (run.left.length > 0 && form.matches && form.matches('[data-plugin-key-form]') && form.elements.identifier) {
            setTimeout(answered, 50, form.elements.identifier.value);
        }
    });

    ['htmx:responseError', 'htmx:sendError', 'htmx:timeout'].forEach(function (name) {
        document.addEventListener(name, function (event) {
            var form = event.detail.elt;
            if (form.matches && form.matches('[data-plugin-key-form]')) {
                setState(form, null);
                showError(form, form.getAttribute('data-failed'));
                moveInstalled();
                showBundle();
            }

            // "More plugins" didn't come: say so, with a way to try again, in place of the loading lines.
            var list = form.closest ? form.closest('.plugin-available') : null;
            var failed = list ? list.querySelector('[data-plugin-load-failed]') : null;
            if (failed) {
                list.querySelector('[data-plugin-loading]').hidden = true;
                failed.hidden = false;
                isListLoaded = true;
                showBundle();
            }
        });
    });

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

    // Before the next plugin in the queue is asked for, so a refused key isn't sent again.
    document.addEventListener('htmx:afterSwap', function (event) {
        var row = event.target;
        var form = row.matches && row.matches('[data-plugin-row]') ? row.querySelector('[data-plugin-key-form]') : null;
        var error = form ? row.querySelector('[data-plugin-error]') : null;
        if (error && form.elements.identifier) {
            readRefusal(form, error);
        }
    });

    document.addEventListener('htmx:load', function (event) {
        var row = event.detail.elt;
        if (row.matches && row.matches('.plugin-available')) {
            isListLoaded = true;
            if (bundle('key') && bundle('key').value !== '') {
                // Pasted before the list was there.
                fillBoxes();
            }
            showBundle();
            goToRow(window.location.hash);

            return;
        }
        if (!row.matches || !row.matches('[data-plugin-row]')) {
            return;
        }

        var form = row.querySelector('[data-plugin-key-form]');
        var error = row.querySelector('[data-plugin-error]');
        var box = form ? keyBox(form) : null;
        if (box && error) {
            // The box is the one from before the answer (hx-preserve), so it doesn't know yet.
            var isQuiet = form.elements.identifier && run.notIncluded.indexOf(form.elements.identifier.value) !== -1 && box.value === '';
            error.classList.toggle('plugin-error--quiet', isQuiet);
            if (error.textContent.trim() !== '' && !isQuiet) {
                box.setAttribute('aria-invalid', 'true');
            } else {
                box.removeAttribute('aria-invalid');
            }
        }

        focusRow(row);
        moveInstalled();
        if (run.left.length === 0 && bundle()) {
            showResult();
        }
        showBundle();
        showTurnOnAll();
    });

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-plugin-turn-on-all]') && turning.left.length === 0) {
            var ids = askingRows(false).map(function (row) {
                return row.id;
            });
            turning = { total: ids.length, left: ids, failed: [], tries: 0, stop: '' };
            part('done').textContent = '';
            turnOnNext();

            return;
        }

        var toggle = event.target.closest('[data-plugin-key-toggle]');
        if (toggle) {
            var box = document.getElementById(toggle.getAttribute('aria-controls'));
            box.hidden = !box.hidden;
            toggle.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
            if (!box.hidden) {
                box.querySelector('input[name="license"]').focus();
            }

        }
    });

    return {};
})();
