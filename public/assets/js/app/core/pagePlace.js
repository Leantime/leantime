/**
 * A person's place in the page content, kept when a save refreshes that content in place
 * (core/modals.js): scroll position, the open tab, open sections, the cursor, and text typed in
 * another form that isn't saved yet.
 *
 *   var place = leantime.pagePlace.remember(oldContent, saved);
 *   … oldContent is replaced by newContent …
 *   place.restoreFields(newContent);  // before scripts run: enhanced selects and editors read them
 *   place.restoreView(newContent);    // after scripts ran
 */
leantime.pagePlace = (function () {

    var OWN_PARTS = '[hx-get][hx-trigger*="load"], [hx-get][hx-trigger*="revealed"], [hx-get][hx-trigger*="intersect"]';

    // Only forms with their own save button: a field that saves itself on change (a status, a due
    // date in a table) is already saved, so the server's value is the right one.
    var hasSaveButton = function (form) {
        return Array.prototype.some.call(form.elements, function (field) { return field.type === 'submit'; });
    };

    var serverValue = function (field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.defaultChecked;
        }
        if (field.tagName === 'SELECT') {
            var chosen = Array.prototype.filter.call(field.options, function (option) { return option.defaultSelected; });
            // Without a chosen option a single select shows its first one.
            if (chosen.length === 0 && !field.multiple && field.options.length > 0) {
                chosen = [field.options[0]];
            }
            return chosen.map(function (option) { return option.value; }).join('\n');
        }
        return field.defaultValue;
    };

    var currentValue = function (field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.checked;
        }
        if (field.tagName === 'SELECT') {
            return Array.prototype.map.call(field.selectedOptions, function (option) { return option.value; }).join('\n');
        }
        return field.value;
    };

    var setValue = function (field, value) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            field.checked = value;
        } else if (field.tagName === 'SELECT') {
            var values = value.split('\n');
            Array.prototype.forEach.call(field.options, function (option) { option.selected = values.indexOf(option.value) !== -1; });
        } else {
            field.value = value;
        }
    };

    /**
     * How to find the same element in the refreshed content: by id, else by what it is and its place
     * among the ones like it, inside the nearest element with an id. Some ids are made up anew on
     * every render (forms.checkbox), so an id that is gone falls back to the same search. Finds
     * nothing when the number of alike elements changed, so nothing ends up in the wrong field.
     *
     * @param {HTMLElement} root  The content the element is in.
     * @param {HTMLElement} element
     * @return {function(HTMLElement): ?HTMLElement}
     */
    var locator = function (root, element) {
        var byId = function (inside, id) { return id ? inside.querySelector('#' + CSS.escape(id)) : null; };

        var selector = element.tagName.toLowerCase();
        ['name', 'type', 'href', 'aria-label', 'hx-get'].forEach(function (attribute) {
            if (element.hasAttribute(attribute)) {
                selector += '[' + attribute + '="' + CSS.escape(element.getAttribute(attribute)) + '"]';
            }
        });
        if (element.type === 'checkbox' || element.type === 'radio') {
            selector += '[value="' + CSS.escape(element.value) + '"]';
        }

        // The boxes around it that have an id, from the inside out, and the content itself.
        var boxes = [];
        for (var box = element.parentElement; box && box !== root; box = box.parentElement) {
            if (box.id) {
                boxes.push(box);
            }
        }
        var places = boxes.concat(root).map(function (box) {
            var alike = Array.prototype.slice.call(box.querySelectorAll(selector));
            return { id: box === root ? null : box.id, index: alike.indexOf(element), count: alike.length };
        });

        return function (newRoot) {
            // The same kind of element: an id is not always used only once.
            var same = element.id ? newRoot.querySelector(element.tagName.toLowerCase() + '#' + CSS.escape(element.id)) : null;
            if (same) {
                return same;
            }
            for (var i = 0; i < places.length; i++) {
                var newBox = places[i].id ? byId(newRoot, places[i].id) : newRoot;
                if (newBox) {
                    var candidates = newBox.querySelectorAll(selector);
                    return candidates.length === places[i].count ? candidates[places[i].index] : null;
                }
            }
            return null;
        };
    };

    // The browser refuses the selection of inputs like email or number.
    var selectionOf = function (field) {
        try {
            return typeof field.selectionStart === 'number' ? [field.selectionStart, field.selectionEnd] : null;
        } catch (error) {
            return null;
        }
    };

    // The values a form is sent with, to tell later what was typed after that.
    var valuesOf = function (form) {
        return new Map(Array.prototype.map.call(form.elements, function (field) { return [field, currentValue(field)]; }));
    };

    // Fields with a value the server doesn't have. In a form that was just saved: what was typed
    // since, or everything when the save was refused.
    var rememberFields = function (root, saved) {
        var fields = [];
        root.querySelectorAll('input, select, textarea').forEach(function (field) {
            if (!field.form || ['hidden', 'submit', 'button', 'file'].indexOf(field.type) !== -1 || !hasSaveButton(field.form)) {
                return;
            }
            var value = currentValue(field);
            var isSent = !!saved && !saved.refused && field.form === saved.form && saved.values.has(field);
            var known = isSent ? saved.values.get(field) : serverValue(field);
            if (value !== known) {
                var panel = field.closest('[data-lt-add-panel]');
                fields.push({
                    find: locator(root, field),
                    was: known,
                    // An "add" form comes back empty after its save.
                    canBeEmpty: isSent,
                    value: value,
                    panel: panel && !panel.hidden ? panel.id : null
                });
            }
        });
        return fields;
    };

    var rememberSections = function (root) {
        return Array.prototype.map.call(root.querySelectorAll('details'), function (section) {
            var summary = section.querySelector('summary');
            return { id: section.getAttribute('data-lt-accordion'), title: summary ? summary.textContent.trim() : '', open: section.open };
        });
    };

    var rememberTabs = function (root) {
        return Array.prototype.map.call(root.querySelectorAll('[data-lt-section-tabs] [role="tab"][aria-selected="true"]'), function (tab) {
            return tab.getAttribute('href');
        });
    };

    // Parts the page loads on its own (<x-global::hx> and the like) come back as grey placeholder lines.
    var rememberParts = function (root) {
        return Array.prototype.map.call(root.querySelectorAll(OWN_PARTS), function (part) {
            return { element: part, find: locator(root, part), html: part.innerHTML };
        });
    };

    // Shows what such a part showed before until its new content arrives, so the page doesn't jump
    // or blink. Only to look at: htmx leaves it alone and it can't be clicked.
    var restoreParts = function (root, parts) {
        parts.forEach(function (part) {
            var target = part.find(root);
            // Still the same element: it moved over with a part that was kept, and it works.
            if (!target || target === part.element || target.closest('[data-lt-was]')) {
                return;
            }
            var before = document.createElement('template');
            before.innerHTML = '<div data-lt-was hx-disable inert style="display:contents">' + part.html + '</div>';
            before.content.querySelectorAll('script').forEach(function (script) { script.remove(); });
            target.replaceChildren(before.content);
        });
    };

    var rememberScroll = function (root) {
        var positions = [];
        root.querySelectorAll('*').forEach(function (element) {
            if (element.scrollTop > 0 || element.scrollLeft > 0) {
                var key = element.id
                    ? '#' + CSS.escape(element.id)
                    : (typeof element.className === 'string' && element.className.trim() !== ''
                        ? '.' + element.className.trim().split(/\s+/).map(function (name) { return CSS.escape(name); }).join('.')
                        : null);
                if (key) {
                    positions.push({ key: key, top: element.scrollTop, left: element.scrollLeft });
                }
            }
        });
        return positions;
    };

    var restoreScroll = function (root, positions) {
        positions.forEach(function (position) {
            var element = root.querySelector(position.key);
            if (element) {
                element.scrollTop = position.top;
                element.scrollLeft = position.left;
            }
        });
    };

    /**
     * @param {HTMLElement} root  The page content that is about to be replaced.
     * @param {{form: HTMLFormElement, values: Map, refused: boolean}} [saved]  The form that was just
     *        sent, its values then (valuesOf), and whether the server refused them.
     */
    var remember = function (root, saved) {
        var windowScroll = { x: window.scrollX, y: window.scrollY };
        var scroll = rememberScroll(root);
        var fields = rememberFields(root, saved);
        var sections = rememberSections(root);
        var tabs = rememberTabs(root);
        var parts = rememberParts(root);
        var active = root.contains(document.activeElement) ? document.activeElement : null;
        var focus = active ? { find: locator(root, active), selection: selectionOf(active) } : null;

        return {
            restoreFields: function (newRoot) {
                fields.forEach(function (field) {
                    var target = field.find(newRoot);
                    // Someone else saved something new here: show that.
                    if (!target || !target.form
                        || (serverValue(target) !== field.was && !(field.canBeEmpty && serverValue(target) === ''))) {
                        return;
                    }
                    setValue(target, field.value);
                });

                newRoot.querySelectorAll('details').forEach(function (section) {
                    var summary = section.querySelector('summary');
                    var id = section.getAttribute('data-lt-accordion');
                    var title = summary ? summary.textContent.trim() : '';
                    var before = sections.find(function (known) { return id ? known.id === id : !known.id && known.title === title; });
                    if (before) {
                        section.open = before.open;
                    }
                });
            },

            restoreView: function (newRoot) {
                restoreParts(newRoot, parts);

                tabs.forEach(function (href) {
                    var tab = newRoot.querySelector('[data-lt-section-tabs] [role="tab"][href="' + CSS.escape(href) + '"]');
                    if (tab && tab.getAttribute('aria-selected') !== 'true') {
                        tab.click();
                    }
                });

                // An open "add one here" form with text in it stays open.
                fields.forEach(function (field) {
                    var panel = field.panel ? document.getElementById(field.panel) : null;
                    if (panel && panel.hidden && leantime.addToggle) {
                        leantime.addToggle.open(panel);
                    }
                });

                // After a save the page can say where the cursor goes next (a form that opens again to
                // add another). Browsers only follow autofocus when a page loads.
                var next = saved ? newRoot.querySelector('[autofocus]') : null;
                var focused = document.activeElement;
                if (next) {
                    next.focus({ preventScroll: true });
                }
                var target = !next && focus && (!focused || focused === document.body) ? focus.find(newRoot) : null;
                if (target) {
                    target.focus({ preventScroll: true });
                    if (focus.selection) {
                        try {
                            target.setSelectionRange(focus.selection[0], focus.selection[1]);
                        } catch (error) { /* not a text field */ }
                    }
                }

                window.scrollTo(windowScroll.x, windowScroll.y);
                restoreScroll(newRoot, scroll);
                // Boards that size/scroll themselves after init get restored once more.
                setTimeout(function () { restoreScroll(newRoot, scroll); }, 300);
            }
        };
    };

    return {
        remember: remember,
        locator: locator,
        valuesOf: valuesOf
    };
})();
