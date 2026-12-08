/**
 * Column focus on boards (elements.board-column-header with `focusable`): clicking a column's
 * title, or Enter / Space on it, highlights that column on its board: the header and every
 * element marked data-lt-column="{key}" inside the same [data-lt-board] (on the To-Do kanban that
 * is the column in every swimlane). Clicking the focused column's title again clears it.
 *
 * Remembered per browser tab and board (sessionStorage "lt-board-focus:{board id}"). A board can
 * name a column to focus on first load with data-lt-board-focus="{key}"; "none" saved by the user
 * keeps it cleared. Applied on load and after every htmx swap, so a board that redraws keeps it.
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
        if (scope.matches && scope.matches('[data-lt-board]')) {
            boards.push(scope);
        }
        if (scope.querySelectorAll) {
            scope.querySelectorAll('[data-lt-board]').forEach(function (board) { boards.push(board); });
        }
        boards.forEach(function (board) {
            var value = saved(board);
            if (value === null) {
                value = board.dataset.ltBoardFocus || null;
            }
            apply(board, value === 'none' ? null : value);
        });
    }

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

    document.addEventListener('click', function (e) {
        var target = e.target.closest && e.target.closest('.lt-column-focus');
        if (target) {
            toggle(target);
        }
    });

    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('lt-column-focus')) {
            e.preventDefault();
            toggle(e.target);
        }
    });

    document.addEventListener('DOMContentLoaded', function () { restore(document); });
    document.addEventListener('htmx:afterSettle', function (e) { restore(e.target); });
})();
