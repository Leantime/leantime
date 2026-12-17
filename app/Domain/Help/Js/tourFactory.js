leantime.tourFactory = (function () {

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
     * The first attach option whose element the user can see right now. An option with "when"
     * only counts while that selector matches something on the page.
     *
     * @param {Array<{selector: string, on: string, when: ?string}>} options
     * @returns {{element: HTMLElement, on: string}|null}
     */
    var firstAttach = function (options) {
        for (var i = 0; i < (options || []).length; i++) {
            var option = options[i];
            if (option.when && !document.querySelector(option.when)) {
                continue;
            }
            var el = firstVisible([option.selector]);
            if (el) {
                return { element: el, on: option.on || 'bottom' };
            }
        }
        return null;
    };

    /**
     * Shepherd steps from a guide tour (HelpGuide::tourForRoute): stops with a title, a text and
     * attach options. A stop whose element isn't on screen shows in the middle of the page.
     *
     * @param {{key: string, stops: Array, closing: ?string}} definition
     * @returns {Array} - Array of tour step definitions
     */
    var getTourDefinition = function (definition) {
        if (!definition || !Array.isArray(definition.stops)) {
            return [];
        }

        var stops = definition.stops;

        return stops.map(function (stop, index) {
            var isLast = index === stops.length - 1;
            var step = {
                id: definition.key + '-' + (index + 1),
                title: stop.title,
                text: function () {
                    var body = document.createElement('div');
                    body.appendChild(paragraph(stop.text));
                    if (isLast && definition.closing) {
                        body.appendChild(paragraph(definition.closing, 'lt-tour-closing'));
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
            var attach = firstAttach(stop.attach);
            if (attach) {
                step.attachTo = attach;
            }
            return step;
        });
    };

    /**
     * Build a tour from a definition. Buttons: Back / Next, and Done on the last stop.
     * The × in the corner ends the tour at any stop.
     * @param {string} tourName - The name of the tour to build
     * @param {Object} definition - The guide tour (key, stops, closing)
     * @returns {Object|null} - Configured Shepherd tour object, null without stops
     */
    var buildTour = function (tourName, definition) {
        var steps = getTourDefinition(definition);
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
     * Start a guide tour. Only the "Show me around" buttons call this; tours never start on their own.
     * @param {string} tourName - The name of the tour
     * @param {Object} definition - The guide tour (key, stops, closing)
     * @returns {Object|null} - The running tour, null without stops
     */
    var startTourFromDefinition = function (tourName, definition) {
        var tour = buildTour(tourName, definition);
        if (tour === null) {
            return null;
        }
        // No animation here; tourBoxes.css also turns off Shepherd's fades under
        // prefers-reduced-motion.
        tour.start();
        return tour;
    };

    /**
     * Start this page's tour by name (kept for callers of the old API). Only the tour of the
     * current page is known here.
     * @param {string} tourName - The name of the tour to start
     * @returns {Object|null}
     */
    var startTour = function (tourName) {
        return leantime.helpGuide ? leantime.helpGuide.startTour(tourName) : null;
    };

    return {
        createTour: createTour,
        buildTour: buildTour,
        startTour: startTour,
        startTourFromDefinition: startTourFromDefinition,
        getTourDefinition: getTourDefinition
    };
})();
