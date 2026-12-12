/**
 * Column focus on boards (elements.board-column-header with `focusable`): clicking anywhere on a
 * column's header (not its menu or a link in it), or Enter / Space on its title, highlights that column
 * (clicking the header again clears it). A click on a column's empty space (not on a card, a row or a
 * control, and not the end of a drag) focuses that column too on its board: the header and every
 * element marked data-lt-column="{key}" inside the same [data-lt-board] (on the To-Do kanban that
 * is the column in every swimlane). Clicking the focused column's title again clears it.
 *
 * Remembered per browser tab and board (sessionStorage "lt-board-focus:{board id}"). A board can
 * name a column to focus on first load with data-lt-board-focus="{key}"; "none" saved by the user
 * keeps it cleared. Applied on load, after every htmx swap (the whole board, or a single header or
 * column body inside it) and after a dialog's soft reload of the page (lt:ui:page.refreshed), so a
 * board that redraws keeps it.
 */
(function () {
    'use strict';

    var KEY_PREFIX = 'lt-board-focus:';

    function saved(board) {
        try {
            return sessionStorage.getItem(KEY_PREFIX + board.dataset.ltBoard);
        } catch (e) {
            return null;
        }
    }

    function save(board, column) {
        try {
            sessionStorage.setItem(KEY_PREFIX + board.dataset.ltBoard, column === null ? 'none' : column);
        } catch (e) {}
    }

    function apply(board, column) {
        board.querySelectorAll('.lt-column-focused').forEach(function (el) {
            el.classList.remove('lt-column-focused');
        });
        board.querySelectorAll('.lt-column-focus[aria-pressed="true"]').forEach(function (el) {
            el.setAttribute('aria-pressed', 'false');
        });
        if (column === null) {
            return;
        }
        board.querySelectorAll('[data-lt-column]').forEach(function (el) {
            if (el.dataset.ltColumn !== column) {
                return;
            }
            el.classList.add('lt-column-focused');
            var toggle = el.querySelector(':scope > .lt-column-focus');
            if (toggle) {
                toggle.setAttribute('aria-pressed', 'true');
            }
        });
    }

    function restore(scope) {
        var boards = [];
        // A swap of the board, of something that contains boards, or of a part inside a board.
        var around = scope.closest ? scope.closest('[data-lt-board]') : null;
        if (around) {
            boards.push(around);
        }
        if (scope.querySelectorAll) {
            scope.querySelectorAll('[data-lt-board]').forEach(function (board) {
                if (boards.indexOf(board) === -1) {
                    boards.push(board);
                }
            });
        }
        boards.forEach(function (board) {
            var value = saved(board);
            if (value === null) {
                value = board.dataset.ltBoardFocus || null;
            }
            if (value === null) {
                // Nothing chosen and no default: a column the page rendered focused (the header's
                // `focused`) is the default, so its bodies light up too. Nothing rendered: no focus.
                var rendered = board.querySelector('.board-column-header.lt-column-focused[data-lt-column]');
                if (rendered === null) {
                    return;
                }
                value = rendered.dataset.ltColumn;
            }
            apply(board, value === 'none' ? null : value);
        });
    }

    // Focuses a column from a click in its body (never clears: a click in empty space shouldn't).
    function focusFrom(body) {
        var board = body.closest('[data-lt-board]');
        if (!board || body.classList.contains('lt-column-focused')) {
            return;
        }
        apply(board, body.dataset.ltColumn);
        save(board, body.dataset.ltColumn);
    }

    // A drag (a card moved with jQuery UI sortable) ends with a click where it was dropped: that
    // isn't a click on the column, so clicks that moved the pointer are ignored.
    var downAt = null;
    // pointerdown, not mousedown: touch and pen taps report where they started too.
    document.addEventListener('pointerdown', function (e) {
        downAt = { x: e.clientX, y: e.clientY };
    }, true);

    function moved(e) {
        return downAt !== null && (Math.abs(e.clientX - downAt.x) > 5 || Math.abs(e.clientY - downAt.y) > 5);
    }

    var CONTROLS = 'a, button, input, select, textarea, label, li, [role="button"], [role="menu"], .dropdown, .dropdown-menu, .ticketBox, form';
    // In a header: the same controls, except the column's own focus toggle. Without li, form and
    // .ticketBox, which can wrap a whole board rather than sit in a header.
    var HEADER_CONTROLS = 'a, button, input, select, textarea, label, [role="button"]:not(.lt-column-focus), [role="menu"], .dropdown, .dropdown-menu';

    function toggle(target) {
        var header = target.closest('[data-lt-column]');
        var board = target.closest('[data-lt-board]');
        if (!header || !board) {
            return;
        }
        var column = header.dataset.ltColumn;
        var next = header.classList.contains('lt-column-focused') ? null : column;
        apply(board, next);
        save(board, next);
    }

    // The whole header is the click target (the title alone is too small to hit), except the
    // controls in it: the column menu, links, buttons and fields keep their own click.
    document.addEventListener('click', function (e) {
        if (!e.target.closest) {
            return;
        }
        // A link, button, field or other control (in the title too) keeps its own click; the
        // title's own toggle (.lt-column-focus, role=button) is the one control that doesn't.
        if (e.target.closest(HEADER_CONTROLS)) {
            return;
        }
        var target = e.target.closest('.lt-column-focus');
        if (!target) {
            var header = e.target.closest('.board-column-header');
            if (!header) {
                // Empty space in a focusable column's body (a column holding its header, or a body
                // marked with the header's key on the same board).
                var body = e.target.closest('[data-lt-column]');
                if (body && !moved(e) && !e.target.closest(CONTROLS) && columnIsFocusable(body)) {
                    focusFrom(body);
                }
                return;
            }
            target = header.querySelector(':scope > .lt-column-focus');
        }
        if (target) {
            toggle(target);
        }
    });

    // A body is focusable when its board has a focusable header with the same key.
    function columnIsFocusable(body) {
        var board = body.closest('[data-lt-board]');
        if (!board) {
            return false;
        }
        var key = body.dataset.ltColumn;
        return Array.prototype.some.call(board.querySelectorAll('.board-column-header[data-lt-column]'), function (h) {
            return h.dataset.ltColumn === key && h.querySelector(':scope > .lt-column-focus') !== null;
        });
    }

    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('lt-column-focus')) {
            e.preventDefault();
            // A held key repeats: one press, one toggle.
            if (e.repeat) {
                return;
            }
            toggle(e.target);
        }
    });

    document.addEventListener('DOMContentLoaded', function () { restore(document); });
    document.addEventListener('htmx:afterSettle', function (e) { restore(e.target); });
    // A dialog saved and the page content was refreshed in place (core/modals.js softReload).
    document.addEventListener('lt:ui:page.refreshed', function () { restore(document); });
})();
