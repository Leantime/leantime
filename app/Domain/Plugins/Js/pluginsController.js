leantime.pluginsController = (function () {
    'use strict';

    /*
     * Plugins > Manage: the license key boxes.
     *
     * The rows are htmx: installs run one at a time (hx-sync on the list) and every answer is the
     * row again. This says "Waiting" and "Installing", catches an empty box before anything is sent,
     * moves the focus with the row, and moves a plugin up under "Installed" once nothing is running.
     *
     * "Bought a bundle?" is one key for every plugin without a key of its own: its button sends them all
     * through that same queue. A key that was used isn't shown any more, only how it ends. Keys are only ever
     * in the boxes and the variables below: they aren't stored, and the server never sends one back.
     *
     * An install without an answer (the server stopped it, or the connection was lost) is looked up, and
     * tried once more when the plugin isn't there. Nobody has to reload the page to find out.
     *
     * "Turn on all" presses "Turn on" in the rows of the plugins that were installed and never turned on.
     */
    var bundleKey = '';
    var run = { total: 0, notIncluded: [], left: [], failed: [], unanswered: [], key: '', isStopped: false };
    var isListLoaded = false;
    var turning = { total: 0, left: [], failed: [], tries: 0, skipped: 0, stop: '' };
    var usedKeys = {}; // The id of a key box => the last key that was sent from it.
    var ownKeys = {}; // The ids of the boxes whose last key was typed in them, and isn't the bundle's.
    var open = {}; // Plugins whose install got no answer: identifier => { isRetry, tries, isRestored }.
    var sent = {}; // Plugins that were asked for and aren't installed: identifier => whether with "Install all".

    var keyBox = function (form) {
        return form.querySelector('input[name="license"]');
    };

    // As the server cleans it: spaces and invisible characters come along when a key is copied.
    var cleanKey = function (key) {
        return key.replace(/[\s\u00A0\u200B-\u200D\u2060\uFEFF]+/g, '');
    };

    // The key a box stands for: what is typed in it, or what was sent from it last ("Try again").
    var keyOf = function (box) {
        return cleanKey(box.value) || usedKeys[box.id] || '';
    };

    // An empty box says how the key it was used with ends. As the server does: of a short key it says nothing.
    var setUsedKey = function (box, key) {
        var label = box.getAttribute('data-label') || box.placeholder;
        usedKeys[box.id] = key;
        if (key === '') {
            delete ownKeys[box.id];
        }
        box.setAttribute('data-label', label);
        box.placeholder = key.length >= 12 ? box.form.getAttribute('data-ending').replace('%s', key.slice(-4)) : label;
    };

    // From here on the key isn't on the page, so it isn't in a screenshot either.
    var useKey = function (box, key) {
        setUsedKey(box, key);
        box.value = '';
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

    // What "Install all" would install: with a bundle's key everything it may cover.
    var filledForms = function () {
        return installForms().filter(function (form) {
            return cleanKey(keyBox(form).value) !== '' || ownKeys[keyBox(form).id]
                || (bundleKey !== '' && form.closest('[data-plugin-never-in-bundles]') === null && run.notIncluded.indexOf(form.elements.identifier.value) === -1);
        });
    };

    var bundle = function (part) {
        return document.querySelector('[data-plugin-bundle' + (part ? '-' + part : '') + ']');
    };

    // How many of the plugins of "Install all" are installed by now.
    var countDone = function () {
        return run.total - run.notIncluded.length - run.failed.length - run.left.length;
    };

    // Out of how many isn't said before the end: the store doesn't tell which plugins are in a bundle. While
    // it runs the button says how many are done.
    var showBundle = function () {
        var button = bundle('install');
        if (!button) {
            return;
        }

        var count = filledForms().length;
        // After a reload it only runs when the server says so.
        var isRunning = run.left.length > 0 && (!run.isRestored || document.querySelector('.plugin-available [data-state]') !== null);
        if (!isRunning && isListLoaded) {
            // The box stays while the key has a use, was refused or covered none of these plugins. "12 of 12
            // installed" stays until the page is left.
            var isDone = run.total > run.notIncluded.length && run.key !== '' && run.failed.length === 0;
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
            ? button.getAttribute('data-running').replace('%s', countDone())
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

    var linkTo = function (row) {
        var link = document.createElement('a');
        link.href = '#' + row.id;
        link.textContent = nameOf(row);

        return link;
    };

    var addLinks = function (line, rows) {
        rows.forEach(function (row, index) {
            line.append(index > 0 ? ', ' : '', linkTo(row));
        });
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
            // "Notes wasn't installed." has the name in it already.
            var around = reason.split(nameOf(reasons[reason][0]));
            if (reasons[reason].length === 1 && around.length === 2) {
                line.append(around[0], linkTo(reasons[reason][0]), around[1]);
            } else {
                addLinks(line, reasons[reason]);
                line.append(reason === '' ? '' : ': ' + reason);
            }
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
        run.unanswered = run.unanswered.filter(function (identifier) {
            return installForm(identifier) !== null;
        });

        done.textContent = '';
        if (run.total === 0) {
            return;
        }

        // A key that covers none of them says "0 of 12", not "0 of 0". Without every answer nobody knows out of how many.
        var included = run.total - run.notIncluded.length;
        if (!run.isPart && run.unanswered.length === 0) {
            done.append(done.getAttribute('data-text').replace('%1$s', included - run.failed.length).replace('%2$s', included || run.total));
        }
        addReasons(done, rows);
    };

    // For after a reload, in this tab: what was asked for and isn't there. Names only, never a key.
    var remember = function () {
        try {
            window.sessionStorage.setItem('leantime.pluginInstalls', JSON.stringify({ sent: sent, done: Math.max(0, countDone()), isPart: run.isPart === true || run.unanswered.length > 0 || (!run.isRestored && run.left.length > 0) }));
        } catch (e) {
            // No storage: then nothing is said after a reload.
        }
    };

    // A new key for the bundle: what the last one did is no news any more.
    var readBundleKey = function () {
        bundleKey = cleanKey(bundle('key').value);
        setUsedKey(bundle('key'), '');
        installForms().forEach(function (form) {
            if (cleanKey(keyBox(form).value) === '') {
                showError(form, '');
            }
        });
        showBundleError('');
        run = { total: 0, notIncluded: [], left: [], failed: [], unanswered: [], key: '', isStopped: false };
        Object.keys(sent).forEach(function (identifier) {
            if (sent[identifier]) {
                delete sent[identifier];
            }
        });
        remember();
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
            unanswered: [],
            key: bundleKey,
            isStopped: false,
            left: forms.map(function (form) {
                return form.elements.identifier.value;
            })
        };
        showBundleError('');
        bundle('done').textContent = '';
        useKey(bundle('key'), bundleKey);
        forms.forEach(function (form) {
            var box = keyBox(form);
            // A box with a key of its own keeps it, also when that was sent before.
            ownKeys[box.id] = ownKeys[box.id] || cleanKey(box.value) !== '';
            useKey(box, cleanKey(box.value) || (ownKeys[box.id] && usedKeys[box.id]) || bundleKey);
            form.requestSubmit();
        });
        showBundle();
    };

    var isInstalled = function (row) {
        return row.querySelector('.plugin-installed') !== null;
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
            remember();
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
        remember();
        showBundle();
        showTurnOnAll();
        if (hadFocus && !run.isRestored) {
            var target = bundle(run.isStopped ? 'key' : 'done');
            target.focus({ preventScroll: true });
            target.scrollIntoView({ block: 'nearest' });
        }
    };

    /* "Turn on all": every plugin that was installed and never turned on, by whoever installed it. Not one someone
       turned off, and not one with a note about what changes for other people. */

    var part = function (name) {
        return document.querySelector('[data-plugin-turn-on-' + name + ']');
    };

    var rowsToTurnOn = function () {
        return Array.prototype.filter.call(document.querySelectorAll('[data-plugin-installed-section] [data-plugin-installed]:not([data-plugin-note])'), function (row) {
            return row.querySelector('[data-plugin-turn-on]') !== null;
        });
    };

    var showTurnOnAll = function () {
        var button = part('all');
        if (!button) {
            return;
        }

        var isRunning = turning.left.length > 0;
        button.hidden = !isRunning && (rowsToTurnOn().length < 2 || run.left.length > 0);
        button.setAttribute('aria-disabled', isRunning ? 'true' : 'false');
        button.textContent = isRunning
            ? button.getAttribute('data-running').replace('%1$s', turning.total - turning.left.length + 1).replace('%2$s', turning.total)
            : button.getAttribute('data-label');
    };

    var askForRow = function (row) {
        window.htmx.ajax('GET', row.getAttribute('hx-get'), { source: row, target: row, swap: 'outerHTML' });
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
        } else if (row && row.hasAttribute('hx-trigger')) {
            // Turned on by hand in the meantime, and not back yet with the plugin loaded.
            askForRow(row);
        } else if (turning.left.length > 0) {
            // Turned on or deleted by hand in the meantime.
            turning.total -= row === null ? 1 : 0;
            turnedOn();
        } else {
            endTurningOn();
        }
    };

    var isOn = function (row) {
        return row.querySelector('.lt-accordion-actions .plugin-state--on') !== null;
    };

    var turnedOn = function () {
        var id = turning.left.shift();
        var row = document.getElementById(id);
        if (row && !isOn(row)) {
            if (row.querySelector('[data-post-field="enable"]') !== null && row.querySelector('[data-problem]') === null) {
                // Someone turned it on and off again after this page was loaded: it stays off.
                turning.total--;
            } else {
                turning.failed.push(id);
            }
        }
        turnOnNext();
    };

    // "8 of 9 turned on", and what is still off with the reason. One that is turned on after all counts too.
    var showTurnedOn = function () {
        var done = part('done');
        turning.failed = turning.failed.filter(function (id) {
            var row = document.getElementById(id);
            // Deleted in another window.
            turning.total -= row === null ? 1 : 0;

            return row !== null && !isOn(row);
        });
        var count = turning.total - turning.skipped - turning.failed.length;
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
        // "2 of 2 turned on" isn't the whole story while others are off.
        var off = Array.prototype.filter.call(document.querySelectorAll('[data-plugin-installed-section] [data-plugin-row]'), function (row) {
            return turning.failed.indexOf(row.id) === -1 && row.querySelector('[data-plugin-turn-on], [data-post-field="enable"]') !== null;
        });
        // Left out on purpose, with the reason. The others were turned off by hand.
        var hasNote = function (row) {
            return row.matches('[data-plugin-note]') || row.querySelector('[data-plugin-note]') !== null;
        };
        [['data-not-turned-on', off.filter(hasNote)], ['data-still-off', off.filter(function (row) { return !hasNote(row); })]].forEach(function (group) {
            if (group[1].length === 0) {
                return;
            }
            var others = document.createElement('div');
            var words = done.getAttribute(group[0]).split('%s');
            others.append(words[0]);
            addLinks(others, group[1]);
            others.append(words[1]);
            done.append(others);
        });
    };

    var endTurningOn = function () {
        var hadFocus = !document.activeElement || document.activeElement === document.body || document.activeElement === part('all');
        var done = part('done');
        turning.skipped = turning.left.length;
        turning.left = [];
        showTurnedOn();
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

    // "Turn on all" is only for plugins that were never turned on, also when this page is older than that.
    document.addEventListener('htmx:configRequest', function (event) {
        var row = turning.left.length > 0 ? event.detail.elt.closest('[data-plugin-row]') : null;
        if (row && row.id === turning.left[0] && /\/manage\/enable/.test(event.detail.path)) {
            event.detail.parameters.onlyNeverTurnedOn = '1';
        }
    });

    // The result asks to turn on the ones it left out by hand: when that is done it no longer lists them.
    document.addEventListener('htmx:afterRequest', function (event) {
        var config = event.detail.requestConfig;
        if (!config || !/\/manage\/(enable|row)/.test(config.path) || event.detail.successful !== true) {
            return;
        }

        // Its row is on the page a moment later.
        setTimeout(function () {
            if (turning.total > 0 && turning.left.length === 0 && turning.stop === '') {
                showTurnedOn();
            }
        }, 50);
    });

    document.addEventListener('htmx:afterRequest', function (event) {
        var config = event.detail.requestConfig;
        var row = config && turning.left.length > 0 ? config.elt.closest('[data-plugin-row]') : null;
        // Not another key that is saved in the meantime.
        if (!row || row.id !== turning.left[0] || !/\/manage\/(enable|row)/.test(config.path)) {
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
                askForRow(now);
            } else {
                stopTurningOn(now, part('done').getAttribute('data-broke'));
            }
        }, 50);
    });

    // What a refused key means for the other boxes that hold the same bundle's key.
    var readRefusal = function (form, error) {
        var problem = error.getAttribute('data-problem');
        // A key of its own that was refused isn't sent again: "Install all" may try the bundle's.
        if (['license_key_unknown', 'plan_ended', 'not_in_bundle'].indexOf(problem) !== -1) {
            delete ownKeys[keyBox(form).id];
        }
        if (run.left.indexOf(form.elements.identifier.value) === -1 || run.key === '' || keyOf(keyBox(form)) !== run.key) {
            return;
        }

        if (problem === 'not_in_bundle') {
            // Nothing is wrong with the key: this plugin just isn't part of it, so it doesn't count.
            run.notIncluded.push(form.elements.identifier.value);
            useKey(keyBox(form), '');
        } else if (problem === 'license_key_unknown' || problem === 'plan_ended') {
            // The answer would be the same for every plugin, so it is asked once and said once.
            run.isStopped = true;
            bundle('error').textContent = error.firstElementChild.textContent;
            bundle('key').setAttribute('aria-invalid', 'true');
            error.textContent = '';
            useKey(keyBox(form), '');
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

        if (isBusy || (box && keyOf(box) === '')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (!isBusy) {
                showError(form, form.getAttribute('data-empty'));
            }

            return;
        }

        if (box) {
            ownKeys[box.id] = ownKeys[box.id] || cleanKey(box.value) !== '';
            useKey(box, keyOf(box));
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
            readBundleKey();
        } else if (event.target.matches && event.target.matches('.plugin-available input[name="license"]')) {
            showBundle();
        }
    });

    // The bundle's key was refused: the plugins that wait with the same key aren't asked for any more.
    document.addEventListener('htmx:beforeRequest', function (event) {
        var form = event.detail.elt;
        if (!run.isStopped || !form.matches || !form.matches('[data-plugin-key-form]') || !form.elements.identifier
            || run.left.indexOf(form.elements.identifier.value) === -1 || keyOf(keyBox(form)) !== run.key) {
            return;
        }

        event.preventDefault();
        setState(form, null);
        useKey(keyBox(form), '');
        settled(form.elements.identifier.value);
    });

    // The box is empty by now: its key goes along in the request body.
    document.addEventListener('htmx:configRequest', function (event) {
        var form = event.detail.elt;
        if (form.matches && form.matches('[data-plugin-key-form]') && keyBox(form)) {
            event.detail.parameters.license = keyOf(keyBox(form));
        }
    });

    document.addEventListener('htmx:beforeSend', function (event) {
        var form = event.detail.elt;
        if (form.matches && form.matches('[data-plugin-key-form]')) {
            setState(form, 'running');
            if (form.elements.identifier) {
                var identifier = form.elements.identifier.value;
                sent[identifier] = sent[identifier] === true || run.left.concat(run.failed).indexOf(identifier) !== -1;
                remember();
            }
        }
    });

    /* No answer to an install */

    // How an install ended is known. Its row is on the page a moment later.
    var settled = function (identifier) {
        setTimeout(function () {
            delete open[identifier];
            if (installForm(identifier) === null || run.notIncluded.indexOf(identifier) !== -1 || (run.isStopped && sent[identifier])) {
                delete sent[identifier];
            }
            remember();
            answered(identifier);
        }, 50);
    };

    // Asks for the row as it is now.
    var ask = function (identifier) {
        var form = installForm(identifier);
        if (form === null) {
            settled(identifier);

            return;
        }

        var row = form.closest('[data-plugin-row]');
        window.htmx.ajax('GET', row.getAttribute('data-plugin-ask'), { source: row, target: row, swap: 'outerHTML' }).catch(function () {
            // htmx:afterRequest below handles it.
        });
    };

    // The server can't be reached at all. Trying again is safe: a plugin that is installed stays as it is.
    var giveUp = function (identifier) {
        var form = installForm(identifier);
        // The store may not have been asked, so it isn't known whether the bundle has this one.
        if (run.left.indexOf(identifier) !== -1) {
            run.unanswered.push(identifier);
        }
        setState(form, null);
        showError(form, form.getAttribute('data-failed'));
        var button = form.querySelector('button');
        button.textContent = form.getAttribute('data-again');
        button.setAttribute('aria-label', button.textContent + ': ' + nameOf(form.closest('[data-plugin-row]')));
        moveInstalled();
        showBundle();
        settled(identifier);
    };

    var identifierOf = function (row) {
        return row.querySelector('[data-plugin-key-form] [name="identifier"]').value;
    };

    // Its row, or "it isn't there": then it is tried once more before anything is said.
    document.addEventListener('htmx:beforeSwap', function (event) {
        var row = event.detail.requestConfig ? event.detail.requestConfig.elt : null;
        if (!row || !row.matches('[data-plugin-ask]') || !event.detail.shouldSwap) {
            return;
        }

        var identifier = identifierOf(row);
        if (!open[identifier] || open[identifier].isRetry || !/data-problem="not_installed"/.test(event.detail.xhr.responseText)) {
            settled(identifier);

            return;
        }

        event.detail.shouldSwap = false;
        open[identifier].isRetry = true;
        setTimeout(function () {
            var form = installForm(identifier);
            setState(form, null);
            form.requestSubmit();
        }, 0);
    });

    // Every request ends here, also one without an answer.
    document.addEventListener('htmx:afterRequest', function (event) {
        var element = event.detail.requestConfig ? event.detail.requestConfig.elt : event.detail.elt;
        var status = event.detail.xhr.status;
        if (!element.matches) {
            return;
        }

        if (element.matches('[data-plugin-key-form]') && element.elements.identifier) {
            var identifier = element.elements.identifier.value;
            if (event.detail.successful && status !== 204) {
                settled(identifier);
            } else {
                open[identifier] = { isRetry: open[identifier] !== undefined, tries: 0 };
                ask(identifier);
            }
        } else if (element.matches('[data-plugin-ask]') && (status === 204 || !event.detail.successful)) {
            var asked = identifierOf(element);
            if (status === 204) {
                // Still at it. The server says when it isn't any more.
                setState(installForm(asked), 'running');
                showBundle();
                setTimeout(ask, 3000, asked);
            } else if ((status === 0 || status >= 500) && ++open[asked].tries < 10) {
                setTimeout(ask, 3000, asked);
            } else {
                giveUp(asked);
            }
        }
    });

    // After a reload: what was asked for in this tab and isn't in the list as installed.
    var restore = function () {
        var saved = null;
        try {
            saved = JSON.parse(window.sessionStorage.getItem('leantime.pluginInstalls'));
        } catch (e) {
            // Nothing to restore.
        }
        if (!saved || Object.keys(sent).length > 0 || run.total > 0) {
            return;
        }

        var ofRun = Object.keys(saved.sent).filter(function (identifier) {
            return saved.sent[identifier];
        });
        var missing = Object.keys(saved.sent).filter(function (identifier) {
            return installForm(identifier) !== null;
        });
        var left = missing.filter(function (identifier) {
            return saved.sent[identifier];
        });
        if (left.length > 0) {
            run = { total: saved.done + ofRun.length, notIncluded: [], left: left, failed: [], unanswered: [], key: '', isStopped: false, isRestored: true, isPart: saved.isPart };
        }
        missing.forEach(function (identifier) {
            sent[identifier] = saved.sent[identifier];
            // Its key is gone, so it can't be tried by itself.
            open[identifier] = { isRetry: true, tries: 0, isRestored: true };
            ask(identifier);
        });
        remember();
    };

    ['htmx:responseError', 'htmx:sendError', 'htmx:timeout'].forEach(function (name) {
        document.addEventListener(name, function (event) {
            var form = event.detail.elt;
            if (form.matches && form.matches('[data-plugin-key-form]') && !form.elements.identifier) {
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
        if (row === document.body) {
            showTurnOnAll();

            return;
        }
        if (row.matches && row.matches('.plugin-available')) {
            isListLoaded = true;
            if (bundle('key')) {
                restore();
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
            var isQuiet = form.elements.identifier && run.notIncluded.indexOf(form.elements.identifier.value) !== -1 && keyOf(box) === '';
            error.classList.toggle('plugin-error--quiet', isQuiet);
            if (error.textContent.trim() !== '' && !isQuiet) {
                box.setAttribute('aria-invalid', 'true');
            } else {
                box.removeAttribute('aria-invalid');
                useKey(box, '');
            }
        }

        // Looked up after a reload: nobody is at that row.
        if (!Object.keys(open).some(function (identifier) {
            return open[identifier].isRestored;
        })) {
            focusRow(row);
        }
        moveInstalled();
        if (run.left.length === 0 && bundle()) {
            showResult();
        }
        showBundle();
        showTurnOnAll();
    });

    document.addEventListener('click', function (event) {
        if (event.target.closest('[data-plugin-turn-on-all]') && turning.left.length === 0) {
            var ids = rowsToTurnOn().map(function (row) {
                return row.id;
            });
            turning = { total: ids.length, left: ids, failed: [], tries: 0, skipped: 0, stop: '' };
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
