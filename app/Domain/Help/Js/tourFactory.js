leantime.tourFactory = (function () {

    /**
     * Where the last stop of the menu tour links to: a page that shows how the tools fit
     * together. Empty until that page exists; while it is empty the last stop shows no link.
     * Set it to a path inside Leantime (e.g. "/help/tools") or a full https:// URL.
     */
    var TOOLS_OVERVIEW_URL = '';

    /**
     * Create a new tour with default settings
     * @param {string} tourName - The name of the tour
     * @returns {Object} - Shepherd tour object
     */
    var createTour = function (tourName) {
        return new Shepherd.Tour({
            useModalOverlay: true,
            defaultStepOptions: {
                classes: 'shepherd-theme-arrows',
                scrollTo: false,
                cancelIcon: {
                    enabled: true,
                    label: leantime.i18n.__("tour.close")
                }
            },
            tourName: tourName
        });
    };

    /**
     * The first of the selectors that matches an element the user can see right now.
     * @param {string[]} selectors
     * @returns {HTMLElement|null}
     */
    var firstVisible = function (selectors) {
        for (var i = 0; i < selectors.length; i++) {
            var el = document.querySelector(selectors[i]);
            if (el && el.getClientRects().length > 0) {
                return el;
            }
        }
        return null;
    };

    var paragraph = function (text, className) {
        var p = document.createElement('p');
        if (className) {
            p.className = className;
        }
        p.textContent = text;
        return p;
    };

    /**
     * The last stop's closing line, plus the link to the tools overview once it exists.
     */
    var closingLine = function () {
        var wrap = document.createElement('div');
        wrap.appendChild(paragraph(leantime.i18n.__("tour.menu.closing"), 'lt-tour-closing'));

        if (TOOLS_OVERVIEW_URL !== '') {
            var link = document.createElement('a');
            link.href = /^https?:\/\//.test(TOOLS_OVERVIEW_URL) ? TOOLS_OVERVIEW_URL : leantime.appUrl + TOOLS_OVERVIEW_URL;
            link.textContent = leantime.i18n.__("tour.menu.tools_overview_link");
            var p = document.createElement('p');
            p.appendChild(link);
            wrap.appendChild(p);
        }

        return wrap;
    };

    /**
     * Get tour definitions for a specific tour.
     *
     * "menu": a quick nod to what each part of the navigation is for. It points at what is on
     * screen: from My Work the left menu holds the user's own pages and the project sections sit
     * inside a project, so stops 3 and 4 point at the project menu when it is open and otherwise
     * show in the middle of the page.
     *
     * @param {string} tourName - The name of the tour
     * @returns {Array} - Array of tour step definitions
     */
    var getTourDefinition = function (tourName) {
        if (tourName !== 'menu') {
            return [];
        }

        var ownWorkMenu = document.querySelector('.leftmenu a[href*="/timesheets/showMy"]')
            ? firstVisible(['.leftmenu .scrollableMenu', '.leftmenu'])
            : null;

        var stops = [
            {
                id: 'own-work',
                title: leantime.i18n.__("tour.menu.own_work_title"),
                text: leantime.i18n.__("tour.menu.own_work_text"),
                element: ownWorkMenu || firstVisible(['.work-modes a[href*="/dashboard/home"]']),
                on: ownWorkMenu ? 'right' : 'bottom'
            },
            {
                id: 'projects',
                title: leantime.i18n.__("tour.menu.projects_title"),
                text: leantime.i18n.__("tour.menu.projects_text"),
                element: firstVisible(['.bigProjectSelector']),
                on: 'bottom'
            },
            {
                id: 'goals-blueprints',
                title: leantime.i18n.__("tour.menu.strategy_title"),
                text: leantime.i18n.__("tour.menu.strategy_text"),
                element: firstVisible(['.leftmenu a[href*="/goalcanvas/dashboard"]', '.leftmenu a[href*="/blueprints/showBoards"]']),
                on: 'right'
            },
            {
                id: 'docs-ideas',
                title: leantime.i18n.__("tour.menu.docs_ideas_title"),
                text: leantime.i18n.__("tour.menu.docs_ideas_text"),
                element: firstVisible(['.leftmenu a[href*="/wiki/show"]', '.leftmenu a[href*="/ideas/"]']),
                on: 'right',
                closing: true
            }
        ];

        return stops.map(function (stop, index) {
            var step = {
                id: stop.id,
                title: stop.title,
                text: function () {
                    var body = document.createElement('div');
                    body.appendChild(paragraph(stop.text));
                    if (stop.closing) {
                        body.appendChild(closingLine());
                    }
                    body.appendChild(paragraph(
                        leantime.i18n.__("tour.menu.step_count")
                            .replace('%1$s', index + 1)
                            .replace('%2$s', stops.length),
                        'lt-tour-step-count'
                    ));
                    return body;
                }
            };
            if (stop.element) {
                step.attachTo = { element: stop.element, on: stop.on };
            }
            return step;
        });
    };

    /**
     * Build a tour from a definition. Buttons: Back / Next, and Done on the last stop.
     * The × in the corner ends the tour at any stop.
     * @param {string} tourName - The name of the tour to build
     * @returns {Object|null} - Configured Shepherd tour object, null for an unknown tour
     */
    var buildTour = function (tourName) {
        var steps = getTourDefinition(tourName);
        if (steps.length === 0) {
            return null;
        }

        var tour = createTour(tourName);

        steps.forEach(function (step, index) {
            var isFirst = index === 0;
            var isLast = index === steps.length - 1;
            var buttons = [];

            if (!isFirst) {
                buttons.push({
                    text: leantime.i18n.__("tour.back"),
                    classes: 'shepherd-button-secondary',
                    action: tour.back
                });
            }

            buttons.push({
                text: leantime.i18n.__(isLast ? "tour.done" : "tour.next"),
                action: isLast ? tour.complete : tour.next
            });

            tour.addStep(Object.assign({}, step, { buttons: buttons }));
        });

        tour.on('complete', function () {
            if (typeof _paq !== 'undefined') {
                _paq.push(['trackEvent', 'Tour', 'Completed', tourName]);
            }
        });

        return tour;
    };

    /**
     * Start a specific tour
     * @param {string} tourName - The name of the tour to start
     * @returns {Object|null} - The running tour, null for an unknown tour
     */
    var startTour = function (tourName) {
        var tour = buildTour(tourName);
        if (tour === null) {
            return null;
        }
        // No animation here; tourBoxes.css also turns off Shepherd's fades under
        // prefers-reduced-motion.
        tour.start();
        return tour;
    };

    return {
        createTour: createTour,
        buildTour: buildTour,
        startTour: startTour,
        getTourDefinition: getTourDefinition,
        toolsOverviewUrl: function () { return TOOLS_OVERVIEW_URL; }
    };
})();
