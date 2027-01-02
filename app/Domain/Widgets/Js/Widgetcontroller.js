leantime.widgetController = (function () {
    var grid = [];

    // The layout on a wide window as it is saved, by grid item id. Below 1200px every widget sits in
    // one column; those positions are only for the screen, and a save from there sends this layout.
    var desktopLayout = {};
    var oneColumn = false;

    // The grid goes to one column a moment before oneColumn is set, and back a moment before it is
    // cleared: in between, the positions on the screen are not the desktop layout either.
    var isNarrow = function () { return oneColumn || window.innerWidth < 1200; };

    var gridItems = function () {
        return Array.from(grid.el.children).filter(function (el) { return el.id in desktopLayout; });
    };

    var rememberDesktopLayout = function () {
        grid.engine.nodes.forEach(function (n) {
            desktopLayout[n.el.id] = { x: n.x, y: n.y, w: n.w, h: n.h, minW: n.minW, minH: n.minH };
        });
    };

    // Puts every widget back in its place when the window gets wide again, the welcome box too.
    var restoreDesktopLayout = function () {
        grid.column(12);
        grid.removeAll(false);
        gridItems()
            .sort(function (a, b) {
                return desktopLayout[a.id].y - desktopLayout[b.id].y || desktopLayout[a.id].x - desktopLayout[b.id].x;
            })
            // A copy: the grid keeps the object it gets and changes it.
            .forEach(function (el) { grid.makeWidget(el, { ...desktopLayout[el.id] }); });
    };

    // The place on a wide window for a widget that is switched on in a narrow one: its own spot when
    // that is free, else below the other widgets.
    var desktopSpot = function (widget) {
        var spot = {
            x: Number(widget.gridX) || 0,
            y: Number(widget.gridY) || 0,
            w: Number(widget.gridWidth) || 2,
            h: Number(widget.gridHeight) || 2,
            minW: Number(widget.gridMinWidth) || undefined,
            minH: Number(widget.gridMinHeight) || undefined
        };
        var others = gridItems().map(function (el) { return desktopLayout[el.id]; });
        var taken = others.some(function (o) {
            return o.x < spot.x + spot.w && spot.x < o.x + o.w && o.y < spot.y + spot.h && spot.y < o.y + o.h;
        });
        if (taken) {
            spot.y = Math.max.apply(null, others.map(function (o) { return o.y + o.h; }));
        }
        return spot;
    };

    // Helper function to find next available position
    var findAvailablePosition = function(widget, grid) {
        let x = widget.gridX || 0;
        let y = widget.gridY || 0;
        let width = widget.gridWidth || 2;
        let height = widget.gridHeight || 2;

        // Try the preferred position first
        if (grid.willItFit({x, y, width, height})) {
            return { x: x, y: y };
        }

        // If preferred position is occupied, find next available spot
        let maxY = Math.max(...grid.engine.nodes.map(n => n.y + n.h), 0);

        // Try positions from top to bottom
        for (let newY = 0; newY <= maxY + 1; newY++) {
            for (let newX = 0; newX <= 12 - width; newX++) {
                if (grid.willItFit({newX, newY, width, height})) {
                    return { x: newX, y: newY };
                }
            }
        }
        return { x: 0, y: maxY + 1 }; // Fallback to bottom
    };

    // Implement safe HTML rendering callback
    GridStack.renderCB = function(el, w) {
        if (w.content) {
            // Using DOMPurify to sanitize content if available
            if (typeof DOMPurify !== 'undefined') {
                el.innerHTML = DOMPurify.sanitize(w.content);
            }
        }
    };


    var initGrid = function () {
        // Read before the grid starts: on a narrow window it changes these at once.
        desktopLayout = {};
        document.querySelectorAll('.grid-stack > .grid-stack-item').forEach(function (el) {
            var size = function (name) { return Number(el.getAttribute(name)) || undefined; };
            desktopLayout[el.id] = {
                x: size('gs-x') || 0,
                y: size('gs-y') || 0,
                w: size('gs-w') || 1,
                h: size('gs-h') || 1,
                minW: size('gs-min-w'),
                minH: size('gs-min-h')
            };
        });

        grid = GridStack.init({
            margin: '0px 15px 15px 0px',
            handle: ".grid-handler-top",
            minRow: 2,
            cellHeight: '30px',
            float: true,
            draggable: {
                handle: '.grid-handler-top',
                appendTo: 'body',
                // scroll: true,
                // scrollSensitivity: 20,
                // scrollSpeed: 10
            },
            lazyLoad: false,
            columnOpts: {
                breakpointForWindow: true,  // test window vs grid size
                breakpoints: [{w:1199, c:1}]
            },
        });

        grid.on('dragstop', function(event, item) {
            saveGrid();
        });

        grid.on('resizestop', function(Event, item) {
            saveGrid();
        });

        // Mobile/tablet (<1200px): force a static single-column grid so that
        // scrolling or tapping a widget doesn't drag/reshuffle it (#3350). The
        // 1-column layout comes from columnOpts.breakpoints above; setStatic
        // disables drag/resize. What still saves here (hiding or adding a widget)
        // saves the desktop layout. Restore the draggable grid on resize up.
        oneColumn = false;
        var applyResponsiveGridMode = function () {
            if (!grid) return;
            var isMobile = window.innerWidth < 1200;
            grid.setStatic(isMobile);
            grid.margin(isMobile ? '0px 5px 5px 0px' : '0px 15px 15px 0px');

            // Hide the low-value welcome/stats widget on mobile. Removing it from
            // the grid engine (keeping the DOM, which CSS hides) and compacting
            // closes the gap its grid rows would otherwise leave behind.
            if (isMobile && !oneColumn) {
                var welcome = document.getElementById('widget_wrapper_welcome');
                if (welcome) {
                    try {
                        grid.removeWidget(welcome, false);
                        grid.compact();
                    } catch (e) { /* grid not ready; CSS still hides it */ }
                }
            }

            var widened = oneColumn && !isMobile;
            oneColumn = isMobile;
            if (widened) {
                restoreDesktopLayout();
                fitWelcome();
            }
        };
        applyResponsiveGridMode();

        // The welcome box is fixed at the top and its content is short: fit its height to the
        // content, so no empty band sits between it and the widgets below. It still grows when
        // its labels wrap (the observer fires on every size change of its content). The widgets
        // below move up to sit right under it, keeping their order and columns. Nothing is
        // saved here: a saved layout only changes when the person moves or resizes a widget.
        // With rows, it takes that height without looking at the content.
        var fitWelcome = function (rows) {
            var welcome = document.getElementById('widget_wrapper_welcome');
            var node = welcome && welcome.gridstackNode;
            // Not on phones (the box is off the grid there) and not before its content has loaded.
            if (!node || window.innerWidth < 1200 || (!rows && !welcome.querySelector('.welcome-widget'))) return;

            // Only when the box has the top rows to itself (the default layout). With a widget
            // beside it (an older layout with a narrower box) it keeps its saved height, so
            // nothing is pushed down or moved up into another widget.
            var others = grid.engine.nodes.filter(function (n) { return n !== node; });
            if (others.some(function (n) { return n.y < node.y + node.h; })) return;

            if (rows) {
                grid.update(welcome, { h: rows });
            } else {
                grid.resizeToContent(welcome);
                try {
                    localStorage.setItem(welcomeRowsKey, String(node.h));
                } catch (e) { /* no storage: the next visit fits it after loading, as the first one does */ }
            }

            var bottom = node.y + node.h;
            if (others.length === 0) return;
            var gap = Math.min.apply(null, others.map(function (n) { return n.y; })) - bottom;
            if (gap <= 0) return;
            others.sort(function (a, b) { return a.y - b.y; }).forEach(function (n) {
                grid.update(n.el, { y: n.y - gap });
            });
        };

        // The height it had last time in this browser, so the widgets below it start in their place
        // and don't move up when its content comes in.
        var welcomeRowsKey = 'leantime.myWork.welcomeRows';
        try {
            var lastRows = Number(localStorage.getItem(welcomeRowsKey));
            if (lastRows > 0 && lastRows < 30) {
                fitWelcome(lastRows);
            }
        } catch (e) { /* no storage */ }

        var welcomeBox = document.querySelector('#widget_wrapper_welcome > .grid-stack-item-content > *');
        if (welcomeBox && typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(function () { window.requestAnimationFrame(function () { fitWelcome(); }); }).observe(welcomeBox);
        }

        var gridResizeTimer;
        window.addEventListener('resize', function () {
            clearTimeout(gridResizeTimer);
            gridResizeTimer = setTimeout(applyResponsiveGridMode, 200);
        });

        // Delegated, so widgets added later from the widget manager get a working menu too.
        jQuery(grid.el).on("click", ".removeWidget", function(){
            removeWidget(jQuery(this).closest(".grid-stack-item")[0]);
        });
        jQuery(grid.el).on("click", ".fitContent", function(){
            resizeWidget(jQuery(this).closest(".grid-stack-item")[0]);
            // The height that fits one column says nothing about the wide window.
            if (!isNarrow()) {
                saveGrid();
            }
        });

        // Hidden until every widget has its place.
        var board = document.getElementById('gridBoard');
        if (board) {
            board.style.opacity = 1;
        }

    };

    // Loads the widgets' content: the named ones right now, the others on the page's ready event.
    // A named widget can arrive before the deferred scripts (sections/header): its own script has to
    // wait for the ready event. All widgets load with the page, also those further down, so nothing
    // is still loading when the person scrolls there.
    var loadContent = function (first) {
        first.forEach(function (id) {
            var content = document.getElementById(id);
            if (content) {
                htmx.process(content);
                loadNow(content);
            }
        });

        jQuery(document).ready(function () {
            document.querySelectorAll('.grid-stack [hx-trigger="revealed"]').forEach(loadNow);
        });
    };

    // htmx marks what it has shown with this attribute; such an element never loads a second time.
    var loadNow = function (content) {
        if (!content.hasAttribute('data-hx-revealed')) {
            content.setAttribute('data-hx-revealed', 'true');
            htmx.trigger(content, 'revealed');
        }
    };

    /**
     * Loads one widget's content again and swaps it in when it is there, so its old content stays in
     * view until then.
     *
     * @param {HTMLElement} mount  The element the dashboard loads the widget into.
     * @return {Promise<void>}
     */
    var refreshWidget = function (mount) {
        // Not loaded yet (further down the page), or it holds an editor someone may be writing in.
        if (mount.querySelector(':scope > .loading-text, .ProseMirror')) {
            return Promise.resolve();
        }

        // My To-Dos and My Projects know how to refresh themselves (how many to-dos were loaded …).
        var widget = mount.querySelector(':scope > [hx-get]') || mount;
        // Taken at the last moment, so scrolling and typing while it loads count too.
        var place = null;
        var rememberPlace = function (event) {
            if (event.detail.elt === widget) {
                place = leantime.pagePlace.remember(mount);
            }
        };
        mount.addEventListener('htmx:beforeSwap', rememberPlace);

        return htmx.ajax('GET', widget.getAttribute('hx-get'), {
            source: widget,
            target: widget,
            swap: widget.getAttribute('hx-swap') || 'innerHTML'
        }).then(function () {
            if (place) {
                place.restoreFields(mount);
                place.restoreView(mount);
            }
        }).finally(function () {
            mount.removeEventListener('htmx:beforeSwap', rememberPlace);
        });
    };

    // A dialog on My Work saved something (core/modals.js): only the widgets load again. The page
    // around them, the grid and the scroll position stay as they are.
    document.addEventListener('lt:ui:page.refreshing', function (event) {
        var mounts = document.querySelectorAll('#gridBoard > .grid-stack .widgetContent > [hx-get]');
        if (!event.cancelable || mounts.length === 0) {
            return;
        }
        event.preventDefault();
        event.detail.ownRefresh = Promise.all(Array.prototype.map.call(mounts, refreshWidget));
    });

    var saveGrid = function() {
        if (!isNarrow()) {
            rememberDesktopLayout();
        }

        let items = gridItems().map(function (el) {
            const place = desktopLayout[el.id];
            const htmxElement = jQuery(el).find("[hx-get]").first();

            return {
                id: htmxElement.attr("id"),
                widgetUrl: htmxElement.attr("hx-get"),
                widgetTrigger: htmxElement.attr("hx-trigger"),
                gridX: place.x,
                gridY: place.y,
                gridWidth: place.w,
                gridHeight: place.h
            };
        });

        // Sort items by Y position first, then X position
        items.sort((a, b) => {
            return a.gridY === b.gridY ? a.gridX - b.gridX : a.gridY - b.gridY;
        });

        let visibilityData = null;

        if(arguments.length > 0 && arguments[0].action === "toggleWidget") {
            visibilityData = {
                widgetId: arguments[0].widgetId,
                visible: arguments[0].visible
            };
        }

        jQuery.post(leantime.appUrl+"/widgets/widgetManager",
            {
                action: "saveGrid",
                data: items,
                visibilityData: visibilityData
            },
            function(data, status){
            });
    };


    var removeWidget = function (el) {
        el.remove();
        grid.removeWidget(el, true);
        saveGrid();
    }

    // Fits a widget to its content on the screen. It doesn't save: a script may call this on page
    // load, and a saved layout only changes when the person changes something.
    var resizeWidget = function (el) {
        let grid = document.querySelector('.grid-stack').gridstack;
        grid.resizeToContent(el, false);
    }

    var toggleWidgetVisibility = function(id, element, widget) {
        let grid = document.querySelector('.grid-stack').gridstack;
        let visible = jQuery(element).is(":checked");

        // Still adding the widget from the last click: it stays switched on until that is done.
        if (element.getAttribute('aria-busy') === 'true') {
            element.checked = true;
            return;
        }

        // Find the next available position
        let position = findAvailablePosition(widget, grid);

        if (!visible) {
            const widgetItem = jQuery("#" + id).closest(".grid-stack-item")[0];
            if (widgetItem) {
                removeWidget(widgetItem);
            }
        } else {
            // The server renders the widget's grid item (same partial as the dashboard). The switch is
            // busy until it is on the grid, so it can't be switched off mid-request. Busy, not disabled:
            // disabled fades the switch, so it looked white first and got its colour only afterwards.
            element.setAttribute('aria-busy', 'true');
            fetch(leantime.appUrl + '/hx/widgets/widgetShell/get?id=' + encodeURIComponent(id), {
                credentials: 'include',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'HX-Request': 'true' }
            })
                .then(function (response) { return response.text(); })
                .then(function (html) {
                    const template = document.createElement('template');
                    template.innerHTML = html.trim();
                    const widgetNode = template.content.querySelector('.grid-stack-item');
                    if (!widgetNode || document.getElementById(widgetNode.id)) {
                        return;
                    }

                    if (isNarrow()) {
                        desktopLayout[widgetNode.id] = desktopSpot(widget);
                    }
                    grid.el.appendChild(widgetNode);
                    grid.makeWidget(widgetNode, {
                        x: widget.gridX || 0,
                        y: widget.gridY || 50,
                        w: widget.gridWidth || 2,
                        h: widget.gridHeight || 2
                    });

                    htmx.process(widgetNode);
                    saveGrid({action: "toggleWidget", widgetId: id, visible: visible});
                })
                .catch(function (error) {
                    element.checked = false;
                    console.error('[widgets] Could not add widget ' + id, error);
                })
                .finally(function () { element.removeAttribute('aria-busy'); });
        }
    }

    // Make public what you want to have public, everything else is private
    return {
        resizeWidget: resizeWidget,
        removeWidget: removeWidget,
        saveGrid: saveGrid,
        initGrid:initGrid,
        loadContent: loadContent,
        toggleWidgetVisibility:toggleWidgetVisibility
    };
})();
