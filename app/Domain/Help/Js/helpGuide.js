/**
 * The help guide in the bottom-right corner (Help/Templates/partials/helpGuide.blade.php).
 *
 * Opens and closes, switches views (hello, steps, page, plugin tabs), starts the page's tour, and
 * saves the person's own state through JSON-RPC (Help.HelpGuide.*). Listeners are on document so
 * they survive in-place page refreshes.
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
        if (view === 'hello' || view === 'steps') {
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

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-hide-steps]', function (event) {
        event.preventDefault();
        var el = root();
        el.querySelectorAll('[data-lt-guide-panel="hello"], [data-lt-guide-panel="steps"], [data-lt-guide-steps-tab]').forEach(function (node) {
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
        if (el.querySelectorAll('.lt-help-guide__tabs [data-lt-guide-view]').length <= 1) {
            var tabs = el.querySelector('.lt-help-guide__tabs');
            if (tabs) {
                tabs.remove();
            }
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
