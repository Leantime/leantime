/**
 * The help guide in the bottom-right corner (Help/Templates/partials/helpGuide.blade.php).
 *
 * Opens and closes, switches views (page, hello, plugin tabs), ticks checklist items that tick on
 * a click or a visit, starts the page's tour, shows the arrow on My ToDos' + for a new account,
 * and saves the person's own state through JSON-RPC (Help.HelpGuide.*). Listeners are on document
 * so they survive in-place page refreshes.
 */
leantime.helpGuide = (function () {

    var root = function () {
        return document.getElementById('lt-help-guide');
    };

    var data = function () {
        var el = document.getElementById('lt-help-guide-data');
        if (!el) {
            return {};
        }
        try {
            return JSON.parse(el.textContent || '{}');
        } catch (e) {
            return {};
        }
    };

    var rpc = function (method, params) {
        if (!leantime.rpc) {
            return;
        }
        leantime.rpc('Help.HelpGuide.' + method, params || {})
            .catch(function (e) { console.error('Help guide: could not save', e); });
    };

    var currentView = function () {
        var el = root();
        return el ? el.getAttribute('data-view') : 'page';
    };

    var isOpen = function () {
        var el = root();
        return !!el && el.classList.contains('is-open');
    };

    var markTabs = function () {
        var el = root();
        if (!el) {
            return;
        }
        var view = currentView();
        el.querySelectorAll('.lt-help-guide__tabs [data-lt-guide-view]').forEach(function (tab) {
            var on = tab.getAttribute('data-lt-guide-view') === view;
            tab.classList.toggle('is-active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    };

    var save = function () {
        var view = currentView();
        rpc('saveState', { open: isOpen(), view: view.indexOf('tab-') === 0 ? 'page' : view });
    };

    var seenSaved = false;

    /**
     * Opening the guide on a page counts as seeing that page's guide: the dot goes away for good.
     */
    var clearDot = function () {
        var el = root();
        var dot = el && el.querySelector('[data-lt-guide-dot]');
        if (dot) {
            dot.remove();
        }
        var page = data().page;
        if (page && !seenSaved) {
            seenSaved = true;
            rpc('markSeen', { page: page });
        }
    };

    var setView = function (view, persist) {
        var el = root();
        if (!el) {
            return;
        }
        if (view === 'hello') {
            if (!el.querySelector('[data-lt-guide-panel="' + view + '"]')) {
                view = 'page';
            }
        }
        el.setAttribute('data-view', view);
        markTabs();
        if (persist !== false) {
            save();
        }
    };

    var open = function (view) {
        var el = root();
        if (!el) {
            return;
        }
        el.classList.add('is-open');
        el.querySelector('[data-lt-guide-open]').setAttribute('aria-expanded', 'true');
        if (view) {
            el.setAttribute('data-view', view);
        }
        markTabs();
        clearDot();
        save();
        var card = el.querySelector('.lt-help-guide__card');
        if (card) {
            card.focus({ preventScroll: true });
        }
    };

    var close = function () {
        var el = root();
        if (!el) {
            return;
        }
        el.classList.remove('is-open');
        var launch = el.querySelector('[data-lt-guide-open]');
        launch.setAttribute('aria-expanded', 'false');
        save();
        launch.focus({ preventScroll: true });
    };

    /**
     * Starts the tour of this page (the "Show me around" button). Never starts on its own.
     */
    var startTour = function () {
        var tour = data().tour;
        if (!tour || !leantime.tourFactory) {
            return null;
        }
        var el = root();
        if (el && el.classList.contains('is-open')) {
            el.classList.remove('is-open');
            el.querySelector('[data-lt-guide-open]').setAttribute('aria-expanded', 'false');
            save();
        }
        return leantime.tourFactory.startTourFromDefinition(tour.key, tour);
    };

    /**
     * The arrow on My ToDos' + (a new account's first visit to My Work). It stays until they add a
     * to-do or close it, then never shows again.
     */
    var coach = null;
    var coachTarget = null;

    var findCoachTarget = function (selector) {
        var targets = document.querySelectorAll(selector);
        for (var i = 0; i < targets.length; i++) {
            if (targets[i].offsetParent !== null) {
                return targets[i];
            }
        }
        return null;
    };

    // The + sits at the right edge of My ToDos, under the open guide card: the arrow goes on its
    // left, or below it when there's no room.
    var placeCoach = function () {
        if (!coach || !coachTarget || !document.body.contains(coachTarget)) {
            return;
        }
        var rect = coachTarget.getBoundingClientRect();
        var width = coach.offsetWidth;
        var height = coach.offsetHeight;
        var left = rect.left - 14 - width >= 8;
        coach.classList.toggle('is-left', left);
        coach.classList.toggle('is-below', !left);
        if (left) {
            coach.style.left = (rect.left - 14 - width) + 'px';
            coach.style.top = (rect.top + rect.height / 2 - height / 2) + 'px';
        } else {
            coach.style.left = Math.max(8, rect.left + rect.width / 2 - 24) + 'px';
            coach.style.top = (rect.bottom + 12) + 'px';
        }
    };

    var attachCoach = function (info) {
        var target = findCoachTarget(info.selector);
        if (coachTarget && coachTarget !== target) {
            coachTarget.classList.remove('lt-help-coach-target');
        }
        coachTarget = target;
        if (!coachTarget) {
            if (coach) {
                coach.hidden = true;
            }
            return;
        }
        coachTarget.classList.add('lt-help-coach-target');
        coach.hidden = false;
        placeCoach();
    };

    var endCoach = function () {
        if (!coach) {
            return;
        }
        coach.remove();
        coach = null;
        if (coachTarget) {
            coachTarget.classList.remove('lt-help-coach-target');
            coachTarget = null;
        }
        rpc('finishCoach', {});
    };

    var startCoach = function (info) {
        if (coach || !info || !info.selector) {
            return;
        }
        coach = document.createElement('div');
        coach.className = 'lt-help-coach';
        coach.setAttribute('role', 'status');
        var text = document.createElement('span');
        text.textContent = info.text;
        var closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.setAttribute('aria-label', info.close);
        closeButton.innerHTML = '<i class="fa fa-xmark" aria-hidden="true"></i>';
        closeButton.addEventListener('click', endCoach);
        coach.appendChild(text);
        coach.appendChild(closeButton);
        coach.hidden = true;
        document.body.appendChild(coach);

        attachCoach(info);
        window.addEventListener('resize', placeCoach);
        window.addEventListener('scroll', placeCoach, true);
        // My ToDos swaps itself in place: point at the new + afterwards.
        document.body.addEventListener('htmx:afterSettle', function () {
            if (coach) {
                attachCoach(info);
            }
        });
        // Adding a to-do is what the arrow asks for.
        document.body.addEventListener('lt:tickets:ticket.created', endCoach);
    };

    var init = function () {
        var el = root();
        if (!el || el.getAttribute('data-lt-guide-ready') === '1') {
            return;
        }
        el.setAttribute('data-lt-guide-ready', '1');
        markTabs();

        var info = data();

        // The one time the guide opens by itself (first visit to My Work): remember it.
        if (info.autoOpen) {
            save();
        }

        // Open on this page (left open, or opened by itself): the page counts as seen.
        if (isOpen()) {
            clearDot();
        }

        // A visit that ticks a checklist item (a To-Dos view other than Kanban): save it.
        (info.autoTick || []).forEach(function (check) {
            rpc('tickItem', { check: check });
        });

        if (info.coach) {
            startCoach(info.coach);
        }

        // "Show me around" from the hello on another page opens My Work with ?helpTour=my-work.
        var params = new URLSearchParams(window.location.search);
        if (params.get('helpTour') && info.tour && info.tour.key === params.get('helpTour')) {
            params.delete('helpTour');
            var query = params.toString();
            window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : '') + window.location.hash);
            window.setTimeout(startTour, 300);
        }
    };

    jQuery(document).on('click', '[data-lt-guide-open]', function (event) {
        event.preventDefault();
        open();
    });

    jQuery(document).on('click', '[data-lt-guide-close]', function (event) {
        event.preventDefault();
        close();
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-view]', function (event) {
        event.preventDefault();
        setView(this.getAttribute('data-lt-guide-view'));
    });

    jQuery(document).on('click', '[data-lt-guide-tour]', function (event) {
        event.preventDefault();
        startTour();
    });

    // Help menu: "Help for this page" opens the guide on This page.
    jQuery(document).on('click', '[data-lt-help-guide-page]', function (event) {
        event.preventDefault();
        open('page');
    });

    jQuery(document).on('click', '[data-lt-guide-close-on-click]', function () {
        close();
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-tick]', function () {
        var key = this.getAttribute('data-lt-guide-tick');
        var row = this.closest('.lt-help-guide__row');
        if (row) {
            row.classList.add('is-done');
        }
        rpc('tickExtra', { extra: key });
    });

    /**
     * Shows a checklist row as done, and moves the highlight to the next open row.
     */
    var tickRow = function (row) {
        if (!row || row.classList.contains('is-done')) {
            return;
        }
        var wasNext = row.classList.contains('is-next');
        row.classList.add('is-done');
        row.classList.remove('is-next');
        var box = row.querySelector('.lt-help-guide__box');
        if (box) {
            box.outerHTML = '<span class="lt-help-guide__check"><i class="fa fa-check" aria-hidden="true"></i></span>';
        }
        var hint = row.querySelector('.lt-help-guide__row-hint');
        if (hint) {
            hint.remove();
        }
        if (wasNext) {
            var nextRow = row.parentElement.querySelector('.lt-help-guide__row:not(.is-done)');
            if (nextRow) {
                nextRow.classList.add('is-next');
            }
        }
    };

    // Checklist items that tick on a click: tick now, then follow the link if there is one.
    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-tick-item]', function () {
        tickRow(this.closest('.lt-help-guide__row'));
        rpc('tickItem', { check: this.getAttribute('data-lt-guide-tick-item') });
    });

    // A to-do was added: "Add one to-do" / "Add a to-do" ticks right away.
    document.addEventListener('lt:tickets:ticket.created', function () {
        document.querySelectorAll('#lt-help-guide [data-lt-guide-live="todo-created"]').forEach(tickRow);
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-event]', function (event) {
        event.preventDefault();
        document.dispatchEvent(new CustomEvent(this.getAttribute('data-lt-guide-event'), {
            detail: { key: this.getAttribute('data-lt-guide-key') }
        }));
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-more]', function (event) {
        event.preventDefault();
        var menu = this.parentElement.querySelector('.lt-help-guide__menu');
        var show = menu.hasAttribute('hidden');
        menu.toggleAttribute('hidden', !show);
        this.setAttribute('aria-expanded', show ? 'true' : 'false');
    });

    // "Hide for good" (My Work): the hello, the ring and "Start here" go; the checklist stays.
    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-hide-steps]', function (event) {
        event.preventDefault();
        var el = root();
        el.querySelectorAll('[data-lt-guide-panel="hello"], .lt-help-guide__bar .lt-help-guide__back, .lt-help-guide__bar .lt-help-guide__more').forEach(function (node) {
            node.remove();
        });
        var ring = el.querySelector('.lt-help-guide__launch .lt-help-guide__ring');
        if (ring) {
            var q = document.createElement('span');
            q.className = 'lt-help-guide__q';
            q.setAttribute('aria-hidden', 'true');
            q.textContent = '?';
            ring.replaceWith(q);
        }
        var small = el.querySelector('.lt-help-guide__launch small');
        if (small) {
            small.remove();
        }
        el.setAttribute('data-view', 'page');
        markTabs();
        rpc('hideGettingStarted', {});
    });

    jQuery(document).on('keydown', function (event) {
        if (event.key === 'Escape' && isOpen() && !document.querySelector('.shepherd-element, .nyroModalCont')) {
            close();
        }
    });

    jQuery(function () {
        init();
    });

    return {
        init: init,
        open: open,
        close: close,
        setView: setView,
        startTour: startTour
    };
})();
