/**
 * Add toggles: the "add one here" control (<x-global::actions.add-toggle>) and the panel it opens
 * (<x-global::actions.add-panel>), on boards and lists.
 *
 * Delegated handlers on document, so toggles rendered later by htmx or a modal work without an
 * init call.
 *
 * Markup contract (written by the components, read here):
 *   toggle  [data-lt-add-toggle][aria-controls=panel id][aria-expanded]
 *           .lt-add-toggle--inline hides itself while its panel is open; --icon stays, pressed.
 *   panel   [data-lt-add-panel]#id, `hidden` while closed.
 *   focus   the panel's [data-lt-add-focus], else its first text field.
 *   opener  [data-lt-add-open=panel id]: something that only opens a panel, e.g. a menu item
 *           ("Add subtask" in a to-do's ⋮). Its click doesn't count as a click outside.
 *   close   [data-lt-add-close] inside a panel (its Cancel): closes and clears the panel, and
 *           puts focus back on its toggle, or for a panel opened by a data-lt-add-open item, on
 *           that item (or the trigger of the menu it sat in, now closed). No inline onclick needed.
 *
 * Hover scopes: a reveal="hover" toggle shows while you point at its [data-lt-add-scope] area. Areas
 * with the same non-empty value count as one (a kanban column's header and its body are separate
 * elements): pointing at any of them marks all of them .lt-add-scope--hover.
 *
 * Keyboard: the toggles are links with role="button", so Space activates them too (Enter already
 * does); Escape in an open panel closes and clears it.
 *
 * Events (bubble from the panel): lt:add:opened, lt:add:closed — detail { panel, toggle }.
 */
leantime.addToggle = (function () {

    var TEXT_FIELDS = 'input[type="text"], input:not([type]), textarea';

    function toggleFor(panel) {
        return document.querySelector('[data-lt-add-toggle][aria-controls="' + CSS.escape(panel.id) + '"]');
    }

    function hasText(panel) {
        return Array.prototype.some.call(panel.querySelectorAll(TEXT_FIELDS), function (field) {
            return field.value.trim() !== '';
        });
    }

    /**
     * Opens or closes a panel.
     *
     * @param {HTMLElement} panel
     * @param {boolean} open
     * @param {{returnFocus?: boolean, clear?: boolean}} [options] returnFocus: back to the toggle
     *        on close; clear: empty the panel's text fields on close (not form.reset(), which
     *        would bring back a value the server rendered, e.g. a headline whose save failed).
     */
    function set(panel, open, options) {
        options = options || {};
        var toggle = toggleFor(panel);

        panel.hidden = !open;
        if (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (toggle.classList.contains('lt-add-toggle--inline')) {
                toggle.hidden = open;
            }
        }

        if (open) {
            // A folded <details> (an accordion) around the panel would keep it out of sight.
            var details = panel.closest('details');
            if (details && !details.open) {
                details.open = true;
            }
            var field = panel.querySelector('[data-lt-add-focus]') || panel.querySelector(TEXT_FIELDS);
            if (field) {
                field.focus();
            }
        } else {
            if (options.clear) {
                panel.querySelectorAll(TEXT_FIELDS).forEach(function (field) { field.value = ''; });
            }
            var back = toggle || openerFocusTarget(panel);
            if (options.returnFocus && back) {
                back.focus();
            }
            panel.ltOpener = null;
        }

        panel.dispatchEvent(new CustomEvent(open ? 'lt:add:opened' : 'lt:add:closed', {
            bubbles: true,
            detail: { panel: panel, toggle: toggle }
        }));
    }

    // Where focus goes back to for a panel opened by a data-lt-add-open item: the item itself if it
    // can still be seen, otherwise the trigger of the menu it sat in (the menu closed on the click).
    function openerFocusTarget(panel) {
        var opener = panel.ltOpener;
        if (!opener || !document.contains(opener)) {
            return null;
        }
        if (opener.offsetParent !== null) {
            return opener;
        }
        var menu = opener.closest('[data-lt-dropdown-float], .dropdown, .btn-group, .inlineDropDownContainer');
        return menu ? menu.querySelector('[data-toggle="dropdown"]') : null;
    }

    function open(panel) {
        set(panel, true);
    }

    function close(panel, options) {
        set(panel, false, options);
    }

    var hovered = [];

    function scopesOf(element) {
        var scope = element && element.closest ? element.closest('[data-lt-add-scope]') : null;
        if (!scope) {
            return [];
        }
        var key = scope.getAttribute('data-lt-add-scope');
        return key ? Array.prototype.slice.call(document.querySelectorAll('[data-lt-add-scope="' + CSS.escape(key) + '"]')) : [scope];
    }

    function setHovered(scopes) {
        if (scopes.length === hovered.length && scopes.every(function (s, i) { return s === hovered[i]; })) {
            return;
        }
        hovered.forEach(function (s) { s.classList.remove('lt-add-scope--hover'); });
        scopes.forEach(function (s) { s.classList.add('lt-add-scope--hover'); });
        hovered = scopes;
    }

    document.addEventListener('mouseover', function (e) {
        setHovered(scopesOf(e.target));
    });

    document.addEventListener('mouseout', function (e) {
        if (!e.relatedTarget) {
            setHovered([]);
        }
    });

    // Pressing an open icon toggle keeps focus in its panel (Safari doesn't focus links on
    // click), so the click closes the panel instead of a click-outside closing it first.
    document.addEventListener('mousedown', function (e) {
        var toggle = e.target.closest && e.target.closest('[data-lt-add-toggle]');
        if (toggle && toggle.getAttribute('aria-expanded') === 'true') {
            e.preventDefault();
        }
    });

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest && e.target.closest('[data-lt-add-toggle]');
        var opener = !toggle && e.target.closest ? e.target.closest('[data-lt-add-open]') : null;
        var ownPanel = toggle ? document.getElementById(toggle.getAttribute('aria-controls'))
            : (opener ? document.getElementById(opener.getAttribute('data-lt-add-open')) : null);

        // A click outside an open panel (including on another panel's toggle) closes it when
        // nothing was typed. (What happens to typed text is the page's call: the kanban saves it.)
        document.querySelectorAll('[data-lt-add-panel]:not([hidden])').forEach(function (panel) {
            if (panel !== ownPanel && !panel.contains(e.target) && !hasText(panel)) {
                close(panel);
            }
        });

        var closer = e.target.closest ? e.target.closest('[data-lt-add-close]') : null;
        var closerPanel = closer ? closer.closest('[data-lt-add-panel]') : null;
        if (closerPanel) {
            e.preventDefault();
            close(closerPanel, { returnFocus: true, clear: true });
            return;
        }

        if (toggle) {
            e.preventDefault();
            if (ownPanel) {
                set(ownPanel, ownPanel.hidden, { returnFocus: true });
            }
        } else if (opener && ownPanel) {
            e.preventDefault();
            ownPanel.ltOpener = opener;
            set(ownPanel, true);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === ' ' || e.key === 'Spacebar') {
            var toggle = e.target.closest && e.target.closest('[data-lt-add-toggle]');
            if (toggle) {
                e.preventDefault();
                toggle.click();
            }
            return;
        }
        if (e.key !== 'Escape') {
            return;
        }
        var panel = e.target.closest && e.target.closest('[data-lt-add-panel]');
        if (panel && !panel.hidden) {
            e.preventDefault();
            close(panel, { returnFocus: true, clear: true });
        }
    });

    return {
        open: open,
        close: close,
        hasText: hasText
    };
})();
