/**
 * The help guide in the bottom-right corner (Help/Templates/partials/helpGuide.blade.php).
 *
 * Opens and closes, switches views (page, plugin tabs), ticks steps that tick on a click or
 * a visit, and points an arrow at things: the + in My To-Dos for a new
 * account (the guide waits closed, then opens once the first to-do is saved), and a step's target
 * when someone presses "Show me". One thing asks for attention at a time. Saves the person's own
 * state through JSON-RPC (Help.HelpGuide.*). Listeners are on document so they survive in-place
 * page refreshes.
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
        var wide = false;
        el.querySelectorAll('.lt-help-guide__tabs [data-lt-guide-view]').forEach(function (tab) {
            var on = tab.getAttribute('data-lt-guide-view') === view;
            tab.classList.toggle('is-active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            // Roving tabindex: Tab reaches the chosen tab; the arrow keys move between tabs.
            tab.setAttribute('tabindex', on ? '0' : '-1');
            if (on && tab.hasAttribute('data-lt-guide-wide')) {
                wide = true;
            }
        });
        // A plugin tab's panel shows while its tab is chosen; a chat tab widens the card.
        el.querySelectorAll('.lt-help-guide__tab-panel').forEach(function (panel) {
            panel.classList.toggle('is-shown', panel.getAttribute('data-lt-guide-panel') === view);
        });
        el.classList.toggle('is-wide', wide);
        announceView();
    };

    // Tells plugins which view shows, so a chat tab can wake up (focus, load) when it opens.
    var lastAnnounced = '';
    var announceView = function () {
        var state = (isOpen() ? 'open:' : 'closed:') + currentView();
        if (state === lastAnnounced) {
            return;
        }
        lastAnnounced = state;
        document.dispatchEvent(new CustomEvent('lt:guide:view', {
            detail: { view: currentView(), open: isOpen() }
        }));
    };

    /**
     * Says something to screen readers through the guide's polite live region (the text is set
     * after a moment, so a repeated message is read again).
     */
    var announce = function (text) {
        var live = document.getElementById('lt-help-guide-live');
        if (!live || !text) {
            return;
        }
        live.textContent = '';
        window.setTimeout(function () {
            live.textContent = text;
        }, 60);
    };

    // Opened by itself, so focus stays where it was: screen readers hear it, with the next step.
    var announceOpened = function () {
        var next = document.querySelector('#lt-help-guide .lt-help-guide__step.is-next .lt-help-guide__step-title');
        if (next && data().announceOpened) {
            announce(data().announceOpened.replace('%s', next.firstChild.textContent.trim()));
        }
    };

    var save = function () {
        rpc('saveState', { open: isOpen(), view: currentView() });
    };

    var seenSaved = false;

    /**
     * Opening the guide on a page counts as seeing that page's guide: the dot goes away for good.
     * Saved once: a page that was already seen when it loaded (pageIsNew is false) isn't sent again.
     */
    var clearDot = function () {
        var el = root();
        var dot = el && el.querySelector('[data-lt-guide-dot]');
        if (dot) {
            dot.remove();
        }
        var info = data();
        if (info.page && info.pageIsNew && !seenSaved) {
            seenSaved = true;
            rpc('markSeen', { page: info.page });
        }
    };

    var setView = function (view) {
        var el = root();
        if (!el) {
            return;
        }
        el.setAttribute('data-view', view);
        markTabs();
        save();
    };

    var open = function (view, grow, quiet) {
        var el = root();
        if (!el) {
            return;
        }
        endCoach();
        endDrag();
        el.classList.toggle('is-growing', !!grow);
        el.classList.add('is-open');
        // Opened once (by the person or by itself): it never opens by itself after that.
        openedAfterTodo = true;
        el.querySelector('[data-lt-guide-open]').setAttribute('aria-expanded', 'true');
        if (view) {
            el.setAttribute('data-view', view);
        }
        markTabs();
        clearDot();
        save();
        if (quiet) {
            announceOpened();
            return;
        }
        el.querySelector('.lt-help-guide__card').focus({ preventScroll: true });
    };

    var close = function (focusButton) {
        var el = root();
        if (!el) {
            return;
        }
        el.classList.remove('is-open');
        el.querySelector('[data-lt-guide-open]').setAttribute('aria-expanded', 'false');
        announceView();
        save();
        if (focusButton !== false) {
            focusLauncher();
        }
    };

    /**
     * The arrow on My To-Dos' + (a new account's first visit to My Work). It stays until they add a
     * to-do or close it, then never shows again.
     */
    var coach = null;
    var coachTarget = null;

    // A selector, or several joined by "||" tried in order: the first visible match wins.
    var findOption = function (selector) {
        var options = String(selector || '').split('||');
        for (var o = 0; o < options.length; o++) {
            var found = [];
            try {
                found = document.querySelectorAll(options[o].trim());
            } catch (e) {
                continue;
            }
            for (var i = 0; i < found.length; i++) {
                if (found[i].offsetParent !== null) {
                    return { el: found[i], index: o };
                }
            }
        }
        return null;
    };

    var findCoachTarget = function (selector) {
        return (findOption(selector) || { el: null }).el;
    };

    /**
     * A big target (a whole widget) is hard to spot from an arrow alone: it gets a ring and the
     * rest of the page dims a little, and the words sit in clear space above or below it. A small
     * target (the +, a button) keeps the bubble with an arrow beside it.
     */
    var spotlight = null;

    var isLarge = function (rect) {
        return rect.height > 140 || rect.width > 360;
    };

    var placeSpotlight = function (rect) {
        if (!spotlight) {
            spotlight = document.createElement('div');
            spotlight.className = 'lt-help-spotlight';
            spotlight.setAttribute('aria-hidden', 'true');
            document.body.appendChild(spotlight);
        }
        placeRing(spotlight, rect, 6);
    };

    var removeSpotlight = function () {
        if (spotlight) {
            spotlight.remove();
            spotlight = null;
        }
    };

    // Whether a box would lie over, or right against, the words of what stands next to the target.
    var coversWords = function (target, left, top, width, height) {
        var beside = Array.prototype.slice.call(target.parentElement.children)
            .concat(Array.prototype.slice.call(target.parentElement.parentElement.children));
        return beside.some(function (el) {
            if (el.contains(target) || !el.textContent.trim()) {
                return false;
            }
            var words = document.createRange();
            words.selectNodeContents(el);
            var r = words.getBoundingClientRect();
            return r.width > 0 && r.left < left + width + 8 && r.right > left - 8 && r.top < top + height + 8 && r.bottom > top - 8;
        });
    };

    var placeCoach = function () {
        if (!coach || !coachTarget || !document.body.contains(coachTarget)) {
            return;
        }
        var rect = coachTarget.getBoundingClientRect();
        var width = coach.offsetWidth;
        var height = coach.offsetHeight;
        var clampLeft = function (x) {
            return Math.max(8, Math.min(x, window.innerWidth - width - 8));
        };
        coach.classList.remove('is-left', 'is-below', 'is-above');
        coach.style.removeProperty('--lt-coach-arrow-x');

        if (isLarge(rect)) {
            placeSpotlight(rect);
            // Above the target when there's room, else below it, else inside its top edge.
            var left = clampLeft(rect.left);
            var top;
            if (rect.top - height - 18 >= 56) {
                top = rect.top - height - 18;
                coach.classList.add('is-above');
            } else if (rect.bottom + 18 + height <= window.innerHeight - 8) {
                top = rect.bottom + 18;
                coach.classList.add('is-below');
            } else {
                top = Math.max(rect.top, 56) + 12;
                left = clampLeft(rect.left + 12);
            }
            coach.style.left = left + 'px';
            coach.style.top = top + 'px';
            coach.style.setProperty('--lt-coach-arrow-x', Math.max(16, Math.min(rect.left + 28 - left, width - 24)) + 'px');
            return;
        }

        removeSpotlight();
        // The + sits at the right edge of My To-Dos: the arrow goes on its left, else on its right, else
        // below it, or above it at the bottom of the screen. Beside it only where it fits and leaves
        // the words next to the target readable.
        var middle = rect.top + rect.height / 2 - height / 2;
        var beside = [rect.left - 14 - width, rect.right + 14].filter(function (x) {
            return x >= 8 && x + width <= window.innerWidth - 8 && !coversWords(coachTarget, x, middle, width, height);
        });
        if (beside.length) {
            coach.classList.toggle('is-left', beside[0] < rect.left);
            coach.style.left = beside[0] + 'px';
            coach.style.top = middle + 'px';
        } else {
            var below = rect.bottom + 12 + height <= window.innerHeight - 8;
            coach.classList.add(below ? 'is-below' : 'is-above');
            var center = rect.left + rect.width / 2;
            var x = clampLeft(center - 24);
            coach.style.left = x + 'px';
            coach.style.setProperty('--lt-coach-arrow-x', Math.max(16, Math.min(center - x - 6, width - 24)) + 'px');
            coach.style.top = (below ? rect.bottom + 12 : rect.top - 12 - height) + 'px';
        }
    };

    // The ring goes on the button itself: a target that is only a wrapper around one
    // button (like New's btn-group) would get a square ring around a round button.
    var coachRing = null;
    var ringFor = function (target) {
        if (parseFloat(getComputedStyle(target).borderTopLeftRadius) > 0) {
            return target;
        }
        var a = target.getBoundingClientRect();
        var kids = Array.prototype.slice.call(target.children);
        for (var i = 0; i < kids.length; i++) {
            var b = kids[i].getBoundingClientRect();
            if (Math.abs(a.width - b.width) < 2 && Math.abs(a.height - b.height) < 2) {
                return kids[i];
            }
        }
        return target;
    };

    var attachCoach = function (info) {
        var target = findCoachTarget(info.selector);
        if (coachRing && coachTarget !== target) {
            coachRing.classList.remove('lt-help-coach-target');
            coachRing = null;
        }
        coachTarget = target;
        if (!coachTarget) {
            coach.hidden = true;
            removeSpotlight();
            return;
        }
        // The open menu drawer lies over the page: the arrow goes over the drawer.
        coach.classList.toggle('is-over-menu', !!coachTarget.closest('.leftmenu'));
        coachRing = ringFor(coachTarget);
        coachRing.classList.add('lt-help-coach-target');
        coach.hidden = false;
        placeCoach();
    };

    var coachInfo = null;
    // A "Show me" arrow gives focus back to the Guide button when it ends.
    var coachFocusBack = false;

    var focusLauncher = function () {
        var launch = document.querySelector('#lt-help-guide [data-lt-guide-open]');
        if (launch) {
            launch.focus({ preventScroll: true });
        }
    };

    var endCoach = function () {
        if (!coach) {
            return;
        }
        closeMenu();
        var hadFocus = coach.contains(document.activeElement) || document.activeElement === document.body;
        coach.remove();
        coach = null;
        if (coachFocusBack && hadFocus) {
            focusLauncher();
        }
        coachFocusBack = false;
        removeSpotlight();
        if (coachRing) {
            coachRing.classList.remove('lt-help-coach-target');
            coachRing = null;
        }
        coachTarget = null;
        // The first-login arrow ends for good; a "Show me" arrow is just gone.
        if (coachInfo && coachInfo.first) {
            rpc('finishCoach', {});
        }
        coachInfo = null;
    };

    // The flag with the words and its ×.
    var makeFlag = function (className, text, onClose) {
        var flag = document.createElement('div');
        flag.className = className;
        flag.setAttribute('tabindex', '-1');
        var words = document.createElement('span');
        words.textContent = text;
        var closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.setAttribute('aria-label', data().closeLabel || 'Close');
        closeButton.innerHTML = '<i class="fa fa-xmark" aria-hidden="true"></i>';
        closeButton.addEventListener('click', onClose);
        flag.appendChild(words);
        flag.appendChild(closeButton);
        document.body.appendChild(flag);
        return flag;
    };

    var startCoach = function (info) {
        if (!info || !info.selector) {
            return;
        }
        if (coach) {
            endCoach();
        }
        coachInfo = info;
        coachFocusBack = !info.first;
        coach = makeFlag('lt-help-coach', info.text, endCoach);
        coach.id = 'lt-help-coach';
        coach.hidden = true;

        attachCoach(info);
        announce(info.text);
        if (!coachTarget || info.first) {
            return;
        }
        if (openMenuFor(coachTarget)) {
            // The drawer slides in for a quarter of a second: the arrow shows once it's there.
            coach.hidden = true;
            window.setTimeout(function () {
                if (coach && coachInfo === info) {
                    attachCoach(info);
                    focusCoach();
                }
            }, 300);
            return;
        }
        focusCoach();
    };

    // "Show me": the arrow takes focus, so keyboard and screen-reader users land on it.
    var focusCoach = function () {
        if (!coachTarget) {
            return;
        }
        coach.focus({ preventScroll: true });
        // Scroll only when the start of the target is out of view (a tall widget stays put).
        var rect = coachTarget.getBoundingClientRect();
        if (rect.top < 60 || rect.top > window.innerHeight - 80) {
            coachTarget.scrollIntoView({ block: 'center', behavior: reducedMotion() ? 'auto' : 'smooth' });
            window.setTimeout(placeCoach, 350);
        }
    };

    /**
     * On phones and tablets the left menu is a drawer that starts closed, so a menu link is off the
     * side of the screen. Opens the drawer when "Show me" points at one, and closes it again when
     * the arrow ends. (The menu doesn't save the drawer's state on these screens.)
     */
    var menuOpened = false;

    var openMenuFor = function (target) {
        var toggle = document.querySelector('.barmenu');
        menuOpened = !!toggle && !!target.closest('.leftmenu') && target.getBoundingClientRect().right <= 0;
        if (menuOpened) {
            toggle.click();
        }
        return menuOpened;
    };

    var closeMenu = function () {
        if (menuOpened && document.querySelector('.mainwrapper.menuopen')) {
            document.querySelector('.barmenu').click();
        }
        menuOpened = false;
    };

    var reducedMotion = function () {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    };

    window.addEventListener('resize', placeCoach);
    window.addEventListener('scroll', placeCoach, true);
    // Part of the page was swapped in place (My To-Dos, or the page behind a window that closed):
    // point at the new + afterwards, end a drag step whose to-do or drop zone is gone, and bring back
    // a "Show me" that stepped aside once its target is there.
    var onSwap = function () {
        if (coach && coachInfo) {
            attachCoach(coachInfo);
        }
        if (drag && !(drag.source.isConnected && drag.target.isConnected)) {
            endDrag();
        }
        document.querySelectorAll('#lt-help-guide [data-lt-guide-show][data-lt-guide-missing]').forEach(function (button) {
            if (showTargetReady(button)) {
                button.hidden = false;
                button.removeAttribute('data-lt-guide-missing');
            }
        });
    };
    document.addEventListener('htmx:afterSettle', onSwap);
    document.addEventListener('lt:ui:page.refreshed', onSwap);
    // The first-visit arrow steps aside once the + is pressed: the form opens right under it.
    document.addEventListener('click', function (event) {
        if (coach && coachInfo && coachInfo.first && coachTarget && coachTarget.contains(event.target)) {
            coach.hidden = true;
        }
    }, true);
    // Using what the arrow points at ends a "Show me" arrow.
    document.addEventListener('pointerdown', function (event) {
        if (coach && coachInfo && !coachInfo.first && coachTarget && coachTarget.contains(event.target)) {
            // The menu stays while its link is being pressed.
            menuOpened = false;
            window.setTimeout(endCoach, 0);
        }
    }, true);

    /**
     * A drag step ("Plan two to-dos", "Move one along"): a ring marked 1 on where the drag starts,
     * a ring marked 2 on where it ends, and the flag pointing at 2 from clear space beside it.
     * Nothing is dimmed or moves, so the to-do to grab stays plain to see. Ends with ×, Escape, or
     * a press on either end.
     */
    var drag = null;

    // The part of an element inside every scrolling box around it (the calendar's time grid is
    // taller than the calendar).
    var clippedBox = function (el) {
        var r = el.getBoundingClientRect();
        var box = { left: r.left, top: r.top, right: r.right, bottom: r.bottom };
        for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            var style = window.getComputedStyle(p);
            if (/(auto|scroll|hidden|clip)/.test(style.overflow + ' ' + style.overflowX + ' ' + style.overflowY)) {
                var pr = p.getBoundingClientRect();
                box.left = Math.max(box.left, pr.left);
                box.top = Math.max(box.top, pr.top);
                box.right = Math.min(box.right, pr.right);
                box.bottom = Math.min(box.bottom, pr.bottom);
            }
        }
        return box;
    };

    // The part of an element you can actually see, also clipped by the window.
    var visibleRect = function (el) {
        var box = clippedBox(el);
        box.top = Math.max(box.top, 56);
        box.bottom = Math.max(Math.min(box.bottom, window.innerHeight - 8), box.top + 24);
        box.right = Math.max(box.right, box.left + 24);
        return { left: box.left, right: box.right, top: box.top, bottom: box.bottom, width: box.right - box.left, height: box.bottom - box.top };
    };

    /** Whether enough of an element is on the screen to grab it or to drop something on it. */
    var onScreen = function (el) {
        var full = el.getBoundingClientRect();
        var box = clippedBox(el);
        var width = Math.min(box.right, window.innerWidth) - Math.max(box.left, 0);
        var height = Math.min(box.bottom, window.innerHeight) - Math.max(box.top, 56);
        return width >= Math.min(80, full.width) && height >= Math.min(60, full.height);
    };

    var placeRing = function (ring, rect, pad) {
        ring.style.left = (rect.left - pad) + 'px';
        ring.style.top = (rect.top - pad) + 'px';
        ring.style.width = (rect.width + pad * 2) + 'px';
        ring.style.height = (rect.height + pad * 2) + 'px';
    };

    var placeDrag = function () {
        if (!drag || !drag.source.isConnected || !drag.target.isConnected) {
            return;
        }
        var from = visibleRect(drag.source);
        var to = visibleRect(drag.target);
        placeRing(drag.ringFrom, from, 5);
        placeRing(drag.ringTo, to, 5);

        // The flag, pointing at ring 2 from space that covers no text: inside the drop zone's empty
        // area first (pointing up at its edge), then beside it, then above it. Always fully on
        // screen, never over ring 1 or over cards and events in the drop zone.
        var label = drag.label;
        label.style.maxWidth = Math.max(180, Math.min(260, to.width - 20)) + 'px';
        var width = label.offsetWidth;
        var height = label.offsetHeight;
        var gap = 16;
        var busy = [from];
        drag.target.querySelectorAll('.ticketBox, .fc-event, .fc-timegrid-event, .fc-daygrid-event').forEach(function (item) {
            var r = item.getBoundingClientRect();
            if (r.width > 0 && r.height > 0) {
                busy.push(r);
            }
        });
        var overlaps = function (box) {
            return busy.some(function (r) {
                return !(box.right < r.left - 6 || box.left > r.right + 6 || box.bottom < r.top - 6 || box.top > r.bottom + 6);
            });
        };
        var midY = to.top + Math.min(60, to.height / 2) - height / 2;
        var candidates = [
            { cls: 'is-below', left: to.left + 10, top: to.top + 18 },
            { cls: '', left: to.right + gap, top: midY },
            { cls: 'is-left', left: to.left - gap - width, top: midY },
            { cls: 'is-above', left: to.left, top: to.top - height - gap }
        ];
        var fits = function (box) {
            return box.left >= 8 && box.right <= window.innerWidth - 8 && box.top >= 56 && box.bottom <= window.innerHeight - 8;
        };
        var pick = null;
        for (var c = 0; c < candidates.length && !pick; c++) {
            var box = { left: candidates[c].left, top: candidates[c].top, right: candidates[c].left + width, bottom: candidates[c].top + height };
            if (fits(box) && !overlaps(box)) {
                pick = candidates[c];
            }
        }
        if (!pick) {
            // Nowhere clear: inside the drop zone, kept on screen.
            pick = { cls: 'is-below', left: Math.max(8, Math.min(to.left + 10, window.innerWidth - width - 8)), top: Math.max(56, Math.min(to.top + 18, window.innerHeight - height - 8)) };
        }
        label.classList.remove('is-left', 'is-above', 'is-below');
        if (pick.cls) {
            label.classList.add(pick.cls);
        }
        label.style.left = pick.left + 'px';
        label.style.top = pick.top + 'px';
        // The point aims at ring 2's edge.
        label.style.setProperty('--lt-coach-arrow-x', Math.max(16, Math.min(to.left + 24 - pick.left, width - 24)) + 'px');
    };

    var endDrag = function () {
        if (!drag) {
            return;
        }
        var hadFocus = drag.label.contains(document.activeElement) || document.activeElement === document.body;
        [drag.ringFrom, drag.ringTo, drag.label].forEach(function (node) { node.remove(); });
        drag = null;
        if (hadFocus) {
            focusLauncher();
        }
    };

    var startDrag = function (source, target, text) {
        endCoach();
        endDrag();

        var makeRing = function (number, kind) {
            var ring = document.createElement('div');
            ring.className = 'lt-help-ring ' + kind;
            ring.setAttribute('aria-hidden', 'true');
            var mark = document.createElement('span');
            mark.className = 'lt-help-ring__number';
            mark.textContent = number;
            ring.appendChild(mark);
            document.body.appendChild(ring);
            return ring;
        };
        var ringFrom = makeRing('1', 'is-from');
        var ringTo = makeRing('2', 'is-to');

        var label = makeFlag('lt-help-coach is-drag', text, endDrag);

        drag = { source: source, target: target, ringFrom: ringFrom, ringTo: ringTo, label: label };
        placeDrag();
        announce(text);
        label.focus({ preventScroll: true });
    };

    window.addEventListener('resize', placeDrag);
    window.addEventListener('scroll', placeDrag, true);
    document.addEventListener('pointerdown', function (event) {
        if (drag && (drag.source.contains(event.target) || drag.target.contains(event.target))) {
            window.setTimeout(endDrag, 0);
        }
    }, true);

    /** Whether what a "Show me" button points at is on the page now. */
    var showTargetReady = function (button) {
        var selector = button.getAttribute('data-lt-guide-show') || '';
        var sourceSelector = button.getAttribute('data-lt-guide-source') || '';
        if (sourceSelector) {
            // Something to drag: the destination has to be there, or another way to do it. Nothing to
            // drag yet: the add button it falls back to will do.
            if (findCoachTarget(sourceSelector)) {
                return !!(findCoachTarget(selector) || findCoachTarget(button.getAttribute('data-lt-guide-far')));
            }
            var emptySelector = button.getAttribute('data-lt-guide-empty') || '';
            return !!(emptySelector && findCoachTarget(emptySelector));
        }
        return !!(selector && findOption(selector));
    };

    /** How long "Show me" waits for a target that loads after the page (a widget, a board). */
    var SHOW_WAIT_MS = 3000;

    /**
     * "Show me": closes the card and points the arrow at the step's target. A target that loads
     * after the page gets up to SHOW_WAIT_MS; the button says it's busy meanwhile. If it's still
     * not there (another view, nothing to point at yet), the button steps aside and comes back
     * once a later swap brings the target (onSwap).
     */
    var showMe = function (button, ticked) {
        var step = button.closest('.lt-help-guide__step');
        if (!ticked && step && step.hasAttribute('data-lt-guide-tick-item')) {
            tickRow(step);
            rpc('tickItem', { check: step.getAttribute('data-lt-guide-tick-item'), route: data().route || '' });
        }
        if (!showTargetReady(button)) {
            if (button.getAttribute('aria-busy') === 'true') {
                return;
            }
            button.setAttribute('aria-busy', 'true');
            button.disabled = true;
            var started = Date.now();
            var startView = currentView();
            var check = function () {
                // Closing the guide, switching its tab or a swap that removes the step cancels the wait.
                var cancelled = !isOpen() || currentView() !== startView || !button.isConnected;
                var ready = showTargetReady(button);
                if (!cancelled && !ready && Date.now() - started < SHOW_WAIT_MS) {
                    window.setTimeout(check, 150);
                    return;
                }
                button.removeAttribute('aria-busy');
                button.disabled = false;
                if (!cancelled && ready) {
                    showMe(button, true);
                } else if (!cancelled) {
                    button.hidden = true;
                    button.setAttribute('data-lt-guide-missing', '1');
                }
            };
            window.setTimeout(check, 150);
            return;
        }
        var selector = button.getAttribute('data-lt-guide-show') || '';
        var match = selector ? findOption(selector) : null;
        var target = match ? match.el : null;
        // The found target may have its own words ("Drag a card to In Progress…").
        var points = (button.getAttribute('data-lt-guide-points') || '').split('||');
        var point = (match && points[match.index]) || button.getAttribute('data-lt-guide-point') || '';
        var sourceSelector = button.getAttribute('data-lt-guide-source') || '';
        if (sourceSelector) {
            var source = findCoachTarget(sourceSelector);
            var emptySelector = button.getAttribute('data-lt-guide-empty') || '';
            // Nothing to drag: point somewhere else instead (the add button, a to-do's status).
            var emptyMatch = !source && emptySelector ? findOption(emptySelector) : null;
            if (emptyMatch) {
                var emptyPoints = (button.getAttribute('data-lt-guide-empty-points') || '').split('||');
                close(false);
                startCoach({ selector: emptySelector, text: emptyPoints[emptyMatch.index] || button.getAttribute('data-lt-guide-empty-point') || point });
                return;
            }
            close(false);
            if (!onScreen(source)) {
                source.scrollIntoView({ block: 'center' });
            }
            // The two ends aren't on the screen together (a phone): point at another way to do it.
            var farSelector = button.getAttribute('data-lt-guide-far') || '';
            if ((!target || !onScreen(target)) && findCoachTarget(farSelector)) {
                startCoach({ selector: farSelector, text: button.getAttribute('data-lt-guide-far-point') || point });
                return;
            }
            startDrag(source, target, point);
            return;
        }
        close(false);
        startCoach({ selector: selector, text: point });
    };

    var init = function () {
        var el = root();
        if (!el || el.getAttribute('data-lt-guide-ready') === '1') {
            return;
        }
        el.setAttribute('data-lt-guide-ready', '1');
        markTabs();
        fitNarrow();

        var info = data();

        // The one time the guide opens by itself (first visit to My Work): remember it.
        if (info.autoOpen) {
            save();
            announceOpened();
        }

        // Open on this page (left open, or opened by itself): the page counts as seen.
        if (isOpen()) {
            clearDot();
        }

        // A visit that ticks a checklist item (a To-Dos view other than Kanban): save it. The page
        // only lists items that aren't saved yet.
        (info.autoTick || []).forEach(function (check) {
            rpc('tickItem', { check: check, route: data().route || '' });
        });

        if (info.coach) {
            startCoach(info.coach);
        }
    };

    jQuery(document).on('click', '[data-lt-guide-open]', function (event) {
        event.preventDefault();
        open();
    });

    // Like any popover: a click on the page outside the card puts it back in the corner.
    document.addEventListener('pointerdown', function (event) {
        var el = root();
        if (!el || !isOpen() || el.contains(event.target)) {
            return;
        }
        if (event.target.closest('.lt-help-coach, .lt-help-ring, .nyroModalCont, .nyroModalBg, .modal, .tippy-box')) {
            return;
        }
        close(false);
    });

    /**
     * Narrow screens (up to 1366px): How it fits stays behind its link so the card stays small.
     */
    var fitNarrow = function () {
        var fits = document.getElementById('lt-help-guide-fits');
        var link = document.querySelector('#lt-help-guide [data-lt-guide-fits]');
        if (!fits || !link || !window.matchMedia('(max-width: 1366px)').matches) {
            return;
        }
        if (link.hasAttribute('hidden')) {
            fits.setAttribute('hidden', '');
            link.removeAttribute('hidden');
        }
    };

    jQuery(document).on('click', '[data-lt-guide-close]', function (event) {
        event.preventDefault();
        close();
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-view]', function (event) {
        event.preventDefault();
        setView(this.getAttribute('data-lt-guide-view'));
    });

    // Tabs: Left/Right (and Home/End) move between Guide and plugin tabs, like any tab list.
    jQuery(document).on('keydown', '#lt-help-guide .lt-help-guide__tabs [role="tab"]', function (event) {
        var tabs = Array.prototype.slice.call(this.parentElement.querySelectorAll('[role="tab"]'));
        var index = tabs.indexOf(this);
        var to = { ArrowRight: index + 1, ArrowLeft: index - 1 + tabs.length, Home: 0, End: tabs.length - 1 }[event.key];
        if (to === undefined) {
            return;
        }
        var next = tabs[to % tabs.length];
        event.preventDefault();
        setView(next.getAttribute('data-lt-guide-view'));
        next.focus();
    });

    // Help menu: "Help for this page" opens the guide on This page.
    jQuery(document).on('click', '[data-lt-help-guide-page]', function (event) {
        event.preventDefault();
        open('page');
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-tick]', function () {
        var key = this.getAttribute('data-lt-guide-tick');
        var row = this.closest('li');
        if (row) {
            row.classList.add('is-done');
        }
        rpc('tickExtra', { extra: key });
    });

    /**
     * Shows a step as done, moves "Next" to the next open step, and updates the count and the bar.
     */
    var tickRow = function (row) {
        if (!row || row.classList.contains('is-done')) {
            return;
        }
        var wasNext = row.classList.contains('is-next');
        row.classList.add('is-done');
        row.classList.remove('is-next');
        row.querySelector('.lt-help-guide__mark').classList.add('is-done');
        var rowTitle = row.querySelector('.lt-help-guide__step-title');
        if (rowTitle && !rowTitle.querySelector('.sr-only')) {
            var doneText = document.createElement('span');
            doneText.className = 'sr-only';
            doneText.textContent = ' (' + (data().doneLabel || 'done') + ')';
            rowTitle.appendChild(doneText);
        }
        if (rowTitle && data().announceDone) {
            announce(data().announceDone.replace('%s', rowTitle.firstChild ? rowTitle.firstChild.textContent.trim() : ''));
        }
        var list = row.parentElement;
        if (wasNext) {
            var nextRow = list.querySelector('.lt-help-guide__step:not(.is-done)');
            if (nextRow) {
                nextRow.classList.add('is-next');
            }
        }
        // My Work: the corner button's ring and "Getting started · 1 of 3" follow the ticks.
        var el = root();
        var total = list.querySelectorAll('.lt-help-guide__step').length;
        var done = list.querySelectorAll('.lt-help-guide__step.is-done').length;
        var small = el.querySelector('.lt-help-guide__launch small');
        if (small && data().launchFormat) {
            small.textContent = data().launchFormat.replace('%1$s', done).replace('%2$s', total);
        }
        el.querySelectorAll('.lt-help-guide__launch .lt-help-guide__leo-steps circle').forEach(function (part, index) {
            part.classList.toggle('is-on', index < done);
            part.classList.toggle('is-off', index >= done);
        });
        // The links that waited for the first to-do.
        el.querySelectorAll('[data-lt-guide-later]').forEach(function (link) { link.hidden = false; });
    };

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-show]', function (event) {
        event.preventDefault();
        showMe(this, false);
    });

    // "How it fits" behind its link (after the first time on a page).
    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-fits]', function (event) {
        event.preventDefault();
        var fits = document.getElementById('lt-help-guide-fits');
        if (!fits) {
            return;
        }
        var show = fits.hasAttribute('hidden');
        fits.toggleAttribute('hidden', !show);
        this.setAttribute('aria-expanded', show ? 'true' : 'false');
    });

    // A to-do was added: "Add one to-do" / "Add a to-do" ticks right away. On a new account the
    // first-login arrow goes and the guide opens by itself, once, on the next step.
    var openedAfterTodo = false;
    var onTodoCreated = function () {
        document.querySelectorAll('#lt-help-guide [data-lt-guide-live="todo-created"]').forEach(tickRow);
        if (coach && coachInfo && coachInfo.first) {
            endCoach();
        }
        if (!data().openAfterTodo || openedAfterTodo || isOpen()) {
            return;
        }
        // Tried once per visit. If the person starts something in the meantime, it waits for the next.
        openedAfterTodo = true;
        var busy = false;
        var onBusy = function () { busy = true; };
        ['pointerdown', 'keydown'].forEach(function (type) { document.addEventListener(type, onBusy, true); });
        window.setTimeout(function () {
            ['pointerdown', 'keydown'].forEach(function (type) { document.removeEventListener(type, onBusy, true); });
            if (!busy && !isOpen() && !document.querySelector('.nyroModalCont')) {
                open('page', true, true);
            }
        }, 500);
    };
    document.addEventListener('lt:tickets:ticket.created', onTodoCreated);

    // Something was saved in a window (a to-do, a milestone, a goal) and the page behind it was
    // refreshed in place. The refreshed page has its own guide: take over the steps it shows as done.
    document.addEventListener('lt:ui:page.refreshed', function (event) {
        var fresh = event.detail && event.detail.page && event.detail.page.getElementById('lt-help-guide');
        if (!fresh) {
            return;
        }
        // A refreshed guide without steps: the page's three are all done.
        var freshRows = fresh.querySelectorAll('.lt-help-guide__step');
        var ticked = Array.prototype.filter.call(document.querySelectorAll('#lt-help-guide .lt-help-guide__step:not(.is-done)'), function (row) {
            var freshRow = freshRows[Array.prototype.indexOf.call(row.parentElement.children, row)];
            return !freshRows.length || (freshRow && freshRow.classList.contains('is-done'));
        });
        ticked.forEach(tickRow);
        if (ticked.some(function (row) { return row.getAttribute('data-lt-guide-live') === 'todo-created'; })) {
            onTodoCreated();
        }
    });

    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-event]', function (event) {
        event.preventDefault();
        document.dispatchEvent(new CustomEvent(this.getAttribute('data-lt-guide-event'), {
            detail: { key: this.getAttribute('data-lt-guide-key') }
        }));
    });

    // "Hide for good" (My Work): the ring and the count go; the checklist stays.
    jQuery(document).on('click', '#lt-help-guide [data-lt-guide-hide-steps]', function (event) {
        event.preventDefault();
        var el = root();
        this.remove();
        // Leo's outline turns into one full ring.
        var ring = el.querySelector('.lt-help-guide__launch .lt-help-guide__ring');
        if (ring) {
            ring.classList.add('is-complete');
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
        if (event.key !== 'Escape' || document.querySelector('.nyroModalCont')) {
            return;
        }
        // Escape in another open widget (a menu, a picker, an editor, a field) is that widget's.
        var target = event.target;
        var inGuide = target.closest && (target.closest('#lt-help-guide') || target.closest('.lt-help-coach'));
        if (!inGuide && target !== document.body && target.closest
            && target.closest('input, textarea, select, [contenteditable="true"], .dropdown-menu, [role="menu"], [role="listbox"], .tippy-box, .select2-container')) {
            return;
        }
        if (drag) {
            endDrag();
        } else if (coach) {
            // The first-visit arrow too: Escape ends it like its ×.
            endCoach();
        } else if (isOpen()) {
            close();
        }
    });

    jQuery(init);

    return {
        init: init,
        open: open,
        close: close,
        setView: setView
    };
})();
