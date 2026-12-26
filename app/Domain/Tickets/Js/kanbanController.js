leantime.kanbanController = (function () {

    /**
     * Initialize keyboard interactions for quick-add forms
     * - Enter: Save and close
     * - Shift+Enter: Save and add another (the form re-opens after the save)
     * Escape (cancel) is the add panel's own (core/addToggle.js).
     */
    var initQuickAddKeyboard = function() {
        document.addEventListener('keydown', function(e) {
            var input = e.target;
            if (!input.matches('[data-quickadd-input]')) return;

            var form = input.closest('[data-quickadd-form]');

            // Prevent multiple submissions
            if (form.dataset.submitting === 'true') {
                e.preventDefault();
                return;
            }

            var stayOpenInput = form.querySelector('[data-stay-open-input]');

            // Enter: Save and close
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                stayOpenInput.value = '0';
                form.requestSubmit();
            }

            // Shift+Enter: Save and stay open
            if (e.key === 'Enter' && e.shiftKey) {
                e.preventDefault();
                stayOpenInput.value = '1';
                form.requestSubmit();
            }

        });
    };

    /**
     * Click outside an open quick-add form with text in it: save it. (An empty one just closes:
     * core/addToggle.js.)
     */
    var initClickOutsideSave = function() {
        // requestSubmit() and the Save button go through the browser's checks (the program board's
        // required project); a form only counts as submitting once it really submits.
        document.addEventListener('submit', function(e) {
            if (e.target.matches && e.target.matches('[data-quickadd-form]')) {
                e.target.dataset.submitting = 'true';
            }
        });

        // A cancelled form drops the error of a failed save, so it doesn't show on the next open.
        document.addEventListener('lt:add:closed', function(e) {
            var panel = e.detail.panel;
            panel.querySelectorAll('[data-quickadd-form]').forEach(function(form) { form.dataset.submitting = 'false'; });
            panel.querySelectorAll('.error-message').forEach(function(message) { message.remove(); });
            panel.querySelectorAll('.quickAddInput.error').forEach(function(input) { input.classList.remove('error'); });
        });

        document.addEventListener('click', function(e) {
            document.querySelectorAll('[data-lt-add-panel]:not([hidden]) [data-quickadd-form]').forEach(function(form) {
                var panel = form.closest('[data-lt-add-panel]');
                var input = form.querySelector('[data-quickadd-input]');
                var isClickInside = panel.contains(e.target)
                    || (e.target.closest && e.target.closest('[aria-controls="' + CSS.escape(panel.id) + '"]'));

                if (isClickInside || form.dataset.submitting === 'true' || input.value.trim() === '') {
                    return;
                }

                form.querySelector('[data-stay-open-input]').value = '0';
                form.requestSubmit();
            });
        });
    };

    /**
     * Equalize column heights within a swimlane content area
     * Sets all columns to the max height for consistent appearance
     * @param {HTMLElement} contentElement - The swimlane content container
     */
    var equalizeColumnHeights = function(contentElement) {
        var columns = contentElement.querySelectorAll('.column .contentInner');
        if (columns.length === 0) return;

        // Reset ALL height styles first to get natural heights
        // This includes height set by setUpKanbanColumns() in ticketsController
        columns.forEach(function(col) {
            col.style.minHeight = '';
            col.style.height = '';
        });

        // Find max height from natural content
        var maxHeight = 0;
        columns.forEach(function(col) {
            var height = col.offsetHeight;
            if (height > maxHeight) {
                maxHeight = height;
            }
        });

        // Set all columns to max height using minHeight (allows growth if needed)
        if (maxHeight > 0) {
            columns.forEach(function(col) {
                col.style.minHeight = maxHeight + 'px';
            });
        }
    };

    /**
     * Reset column heights to natural height
     * @param {HTMLElement} contentElement - The swimlane content container
     */
    var resetColumnHeights = function(contentElement) {
        var columns = contentElement.querySelectorAll('.column .contentInner');
        columns.forEach(function(col) {
            col.style.minHeight = '';
            col.style.height = '';  // Clear height set by setUpKanbanColumns()
        });
    };

    /**
     * Initialize column heights for all expanded swimlanes on page load
     * Uses requestAnimationFrame to ensure DOM is fully rendered before measuring
     */
    var initExpandedColumnHeights = function() {
        // Wait for next frame to ensure DOM is painted
        requestAnimationFrame(function() {
            // Double RAF for extra safety (after layout + paint)
            requestAnimationFrame(function() {
                var expandedContents = document.querySelectorAll('.kanban-swimlane-content:not(.collapsed)');
                expandedContents.forEach(function(content) {
                    equalizeColumnHeights(content);
                });
            });
        });
    };

    /**
     * Toggle swimlane collapse/expand
     * Two states only:
     * - Expanded: full ticket cards
     * - Collapsed: compact ticket cards
     * @param {string} swimlaneId - Swimlane identifier
     */
    var toggleSwimlane = function(swimlaneId) {
        var row = document.getElementById('swimlane-row-' + swimlaneId);
        var sidebar = document.querySelector('.kanban-swimlane-sidebar[data-swimlane-id="' + swimlaneId + '"]');
        var content = document.getElementById('swimlane-content-' + swimlaneId);

        if (!row || !sidebar || !content) {
            console.error('Swimlane elements not found for ID:', swimlaneId);
            return;
        }

        var isExpanded = sidebar.getAttribute('aria-expanded') === 'true';
        var newExpanded = !isExpanded;

        // Update aria-expanded on sidebar
        sidebar.setAttribute('aria-expanded', newExpanded.toString());

        // Update chevron icon
        var chevronIcon = sidebar.querySelector('.kanban-lane-chevron i');
        if (chevronIcon) {
            chevronIcon.className = newExpanded ? 'fa fa-chevron-down' : 'fa fa-chevron-right';
        }

        // Update data-expanded attribute on row (CSS uses this for styling)
        row.setAttribute('data-expanded', newExpanded.toString());

        // Toggle state on content area
        if (newExpanded) {
            content.classList.remove('collapsed');
            // Equalize column heights so empty columns match tallest
            equalizeColumnHeights(content);
        } else {
            content.classList.add('collapsed');
            // Equalize column heights when collapsed - maintain visual alignment
            equalizeColumnHeights(content);
        }

        // Persist per-user UI state via JSON-RPC
        leantime.rpc('Api.Api.setSubmenuState', {
            // Per grouping, so lanes of different groupings with the same id (user 2, sprint 2,
            // milestone 2) keep their own fold state. Read in showKanban.blade.php.
            submenu: 'swimlane_' + (leantime.kanbanGroupBy || '') + '_' + swimlaneId,
            state: newExpanded ? 'open' : 'closed'
        }).catch(function (error) {
            console.error('Could not persist swimlane state', error);
        });
    };

    /**
     * Initialize keyboard support for swimlane headers
     * - Enter/Space: Toggle swimlane
     * - Arrow keys: Navigate between swimlanes
     */
    var initSwimlaneKeyboard = function() {
        document.addEventListener('keydown', function(e) {
            var header = e.target.closest('[data-swimlane-id]');
            if (!header) return;

            var swimlaneId = header.getAttribute('data-swimlane-id');

            // Enter or Space to toggle
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                toggleSwimlane(swimlaneId);
            }

            // Arrow Up/Down to navigate between swimlanes
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var allHeaders = Array.from(document.querySelectorAll('[data-swimlane-id]'));
                var currentIndex = allHeaders.indexOf(header);

                if (e.key === 'ArrowDown' && currentIndex < allHeaders.length - 1) {
                    allHeaders[currentIndex + 1].focus();
                } else if (e.key === 'ArrowUp' && currentIndex > 0) {
                    allHeaders[currentIndex - 1].focus();
                }
            }
        });
    };

    /**
     * Initialize Tippy.js tooltips for swimlane header elements
     */
    var initProgressBarTooltips = function() {
        if (typeof tippy === 'undefined') {
            return;
        }

        var tippyConfig = {
            allowHTML: true,
            placement: 'top',
            arrow: true,
            theme: 'light-border',
            trigger: 'mouseenter focus',
            delay: [500, 0] // 500ms show delay, 0ms hide delay
        };

        // All swimlane header elements with tooltips
        var tooltipSelectors = [
            '.status-segment[data-tippy-content]',      // Progress bar segments
            '.time-indicator[data-tippy-content]',      // Time indicators (overdue, due soon, stale)
            '.kanban-lane-count[data-tippy-content]',   // Count badges
            '.tshirt-icon[data-tippy-content]',         // Effort icons
            '.thermometer-icon[data-tippy-content]',    // Priority icons
            '.user-avatar[data-tippy-content]',         // User avatars
            '.type-icon[data-tippy-content]',           // Type icons
            '.sprint-icon[data-tippy-content]',         // Sprint icons
            '.milestone-icon[data-tippy-content]',      // Milestone icons
            '.swimlane-header-label[data-tippy-content]' // Swimlane labels
        ];

        tooltipSelectors.forEach(function(selector) {
            var elements = document.querySelectorAll(selector);
            if (elements.length > 0) {
                tippy(elements, tippyConfig);
            }
        });
    };

    /**
     * Initialize column heights for all collapsed swimlanes on page load
     * Equalize heights so columns visually align even when collapsed
     */
    var initCollapsedColumnHeights = function() {
        var collapsedContents = document.querySelectorAll('.kanban-swimlane-content.collapsed');
        collapsedContents.forEach(function(content) {
            equalizeColumnHeights(content);
        });
    };

    /**
     * Initialize sticky swimlane sidebars using scroll listener and transform
     * Uses transform instead of position:fixed to avoid layout shifts
     */
    var initStickySwimlaneSidebars = function() {
        var rows = document.querySelectorAll('.kanban-swimlane-row');
        if (rows.length === 0) return;

        // Skip on mobile (vertical layout doesn't need sticky)
        if (window.innerWidth <= 768) return;

        var STICKY_TOP = 120; // Distance from viewport top when sticky

        var updateStickyPositions = function() {
            rows.forEach(function(row) {
                var sidebar = row.querySelector('.kanban-swimlane-sidebar');
                var sidebarInner = row.querySelector('.kanban-swimlane-sidebar-inner');
                var sentinel = row.querySelector('.kanban-swimlane-sentinel');
                if (!sidebar || !sidebarInner || !sentinel) return;

                var sentinelRect = sentinel.getBoundingClientRect();
                var sidebarRect = sidebar.getBoundingClientRect();

                // Calculate if sidebar content should be sticky
                var shouldBeSticky = sentinelRect.top < STICKY_TOP && sidebarRect.bottom > (STICKY_TOP + 100);

                if (shouldBeSticky) {
                    // Calculate how much to translate the inner content
                    var translateY = STICKY_TOP - sidebarRect.top;

                    // Don't translate beyond the sidebar bottom
                    var maxTranslate = sidebarRect.height - sidebarInner.offsetHeight - 12;
                    translateY = Math.min(translateY, Math.max(0, maxTranslate));

                    sidebar.classList.add('is-sticky');
                    sidebarInner.style.transform = 'translateY(' + translateY + 'px)';
                } else {
                    sidebar.classList.remove('is-sticky');
                    sidebarInner.style.transform = '';
                }
            });
        };

        // Update on scroll
        window.addEventListener('scroll', updateStickyPositions, { passive: true });

        // Initial check
        updateStickyPositions();
    };

    /**
     * The next cards of a long column (partials/kanbanCards.blade.php): tell the server which cards
     * the page has, and give the new ones what the page's first cards got.
     */
    var initMoreCards = function() {
        document.addEventListener('htmx:configRequest', function(e) {
            if (!e.target.matches('[data-lt-more-cards]')) return;

            // One value: a list of fields would run into PHP's max_input_vars on a long board.
            e.detail.parameters.onPage = Array.from(document.querySelectorAll('.kanbanBoard .ticketBox'), function(card) {
                return card.id.replace('ticket_', '');
            }).join(',');
        });

        document.addEventListener('htmx:beforeSwap', function(e) {
            var button = e.target;
            if (!button.matches('[data-lt-more-cards]') || !e.detail.shouldSwap) return;

            var column = button.closest('.contentInner');
            var hadFocus = button === document.activeElement;
            var lastCard = button.previousElementSibling;

            // The new cards took the button's place: htmx reports it on the column, as the button is gone.
            column.addEventListener('htmx:afterOnLoad', function() {
                cardsAdded(column, lastCard, hadFocus);
            }, { once: true });
        });

        // A dialog that changed something refreshes the board: keep the cards that were loaded.
        document.addEventListener('lt:ui:page.refreshing', function(e) {
            var shown = {};
            document.querySelectorAll('.kanbanBoard .contentInner[data-lt-cards-added]').forEach(function(column) {
                var lane = column.dataset.ltLane;
                shown[lane] = shown[lane] || {};
                shown[lane][column.dataset.ltColumn] = column.querySelectorAll('.ticketBox').length;
            });
            e.detail.headers['X-Kanban-Cards'] = JSON.stringify(shown);
        });
    };

    // Cards that arrived after lastCard, which is whatever stood above the button.
    var cardsAdded = function(column, lastCard, hadFocus) {
        var added = Array.from(column.querySelectorAll('.ticketBox')).filter(function(card) {
            return lastCard.compareDocumentPosition(card) & Node.DOCUMENT_POSITION_FOLLOWING;
        });
        column.dataset.ltCardsAdded = '';

        // Only people who can edit can drag; the page sets up its first cards the same way.
        if (jQuery(column).hasClass('ui-sortable')) {
            leantime.ticketsController.initDueDateTimePickers();
            // A card being dragged can be dropped between the new ones.
            jQuery('.kanbanBoard .ui-sortable-helper').closest('.contentInner').sortable('refresh');
        } else {
            leantime.authController.makeInputReadonly(column);
        }

        leantime.ticketsController.updateBoardCounts();
        equalizeColumnHeights(column.closest('.kanbanBoard'));
        // Lines between cards follow a resize; lanes below this one moved down.
        window.dispatchEvent(new Event('resize'));

        drawSubtaskLines(added);

        if (hadFocus && added.length > 0) {
            added[0].querySelector('h4 a').focus();
        }
    };

    // The page draws the lines between its first cards; these are the ones with a new card at either end.
    var drawSubtaskLines = function(added) {
        if (!leantime.ticketsController.initSubtaskLine) return;

        document.querySelectorAll('.kanbanBoard .ticketBox[data-lt-parent]').forEach(function(card) {
            var parentId = card.dataset.ltParent;
            if (added.includes(card) || added.includes(document.getElementById('ticket_' + parentId))) {
                leantime.ticketsController.initSubtaskLine(parentId, card.id.replace('ticket_', ''));
            }
        });
    };

    // Initialize on page load
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() {
            initQuickAddKeyboard();
            initClickOutsideSave();
            initSwimlaneKeyboard();
            initProgressBarTooltips();
            initStickySwimlaneSidebars();
            initCollapsedColumnHeights();
            initExpandedColumnHeights();
            initMoreCards();
        });
    } else {
        initQuickAddKeyboard();
        initClickOutsideSave();
        initSwimlaneKeyboard();
        initProgressBarTooltips();
        initStickySwimlaneSidebars();
        initCollapsedColumnHeights();
        initExpandedColumnHeights();
        initMoreCards();
    }

    // Make public what you want to have public, everything else is private
    return {
        initQuickAddKeyboard: initQuickAddKeyboard,
        initClickOutsideSave: initClickOutsideSave,
        toggleSwimlane: toggleSwimlane,
        initSwimlaneKeyboard: initSwimlaneKeyboard,
        initProgressBarTooltips: initProgressBarTooltips,
        equalizeColumnHeights: equalizeColumnHeights,
        resetColumnHeights: resetColumnHeights,
        initCollapsedColumnHeights: initCollapsedColumnHeights,
        initExpandedColumnHeights: initExpandedColumnHeights,
        initStickySwimlaneSidebars: initStickySwimlaneSidebars
    };

})();
