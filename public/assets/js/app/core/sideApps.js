/**
 * Side apps: the icon rail on the right edge of the screen and the panel an app opens in.
 * Markup: app/Views/Templates/sections/sideApps.blade.php, styles: css/components/side-apps.css.
 *
 * One app is open at a time. Clicking a rail button opens its app, clicking the open app's button
 * (or the panel's close button) closes it. The body is an htmx fragment: a rail button carries
 * its url (data-url) and the events that re-fetch it (data-trigger).
 *
 * The open app (its id, or "closed") and the panel width are saved per user (UiState "sideApps.open" /
 * "sideApps.width"); the server renders the panel open on the next page load and this file
 * mounts the body again. Apps therefore restore their own state every time they render.
 *
 * On phones the open app covers the page, so every page starts with the panel closed there, and
 * opening or closing it isn't saved: it would change what the person sees on their computer.
 */
leantime.sideApps = (function () {

    var KEYBOARD_STEP = 20;

    // Same width as in side-apps.css.
    var phoneScreen = window.matchMedia('(max-width: 767px)');

    var wrapper = null;
    var panel = null;
    var saveWidthTimer = null;

    var saveState = function (name, value) {
        leantime.rpc('Api.Api.setSubmenuState', { submenu: name, state: String(value) })
            .catch(function (error) { console.error('Could not save the side app state', error); });
    };

    var saveOpenApp = function (value) {
        if (!phoneScreen.matches) {
            saveState('sideApps.open', value);
        }
    };

    var railButtons = function () {
        return Array.prototype.slice.call(wrapper.querySelectorAll('.lt-sideapp-button'));
    };

    var buttonOf = function (appId) {
        return railButtons().find(function (button) {
            return button.getAttribute('data-sideapp') === appId;
        }) || null;
    };

    // The width the open panel takes up: things that float in the bottom right corner (the help
    // guide) keep clear of it. The panel is 0 wide while it is closed.
    var trackPanelWidth = function () {
        new ResizeObserver(function () {
            document.body.style.setProperty('--lt-sideapp-taken', Math.round(panel.offsetWidth) + 'px');
        }).observe(panel);
    };

    // Charts, calendars and DataTables in the page content re-measure on resize.
    var announceLayoutChange = function () {
        window.dispatchEvent(new Event('resize'));
    };

    // A fresh body element per app. The old one is released first: its htmx triggers, editors and
    // selects are also registered outside of it.
    var replaceBody = function () {
        var oldBody = panel.querySelector('.lt-sideapp-body');
        var body = document.createElement('div');
        body.className = 'lt-sideapp-body';
        leantime.modals.releaseContent(oldBody, true);
        oldBody.replaceWith(body);
        return body;
    };

    var mountBody = function (button) {
        var body = replaceBody();
        body.setAttribute('hx-get', button.getAttribute('data-url'));
        body.setAttribute('hx-trigger', button.getAttribute('data-trigger'));
        body.setAttribute('hx-swap', 'innerHTML');
        body.appendChild(document.getElementById('lt-sideapp-loader').content.cloneNode(true));
        htmx.process(body);
    };

    var markActive = function (activeButton) {
        railButtons().forEach(function (button) {
            var isActive = button === activeButton;
            button.classList.toggle('active', isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
    };

    var show = function (button) {
        panel.querySelector('.lt-sideapp-title').textContent = button.getAttribute('data-title');

        var link = panel.querySelector('.lt-sideapp-link');
        var href = button.getAttribute('data-href');
        link.hidden = !href;
        if (href) {
            link.setAttribute('href', href);
        } else {
            link.removeAttribute('href');
        }

        panel.hidden = false;
        panel.setAttribute('data-open', button.getAttribute('data-sideapp'));
        wrapper.classList.add('lt-sideapp-open');
        markActive(button);
        mountBody(button);
        announceLayoutChange();
    };

    var open = function (appId) {
        var button = buttonOf(appId);
        if (!button) {
            return;
        }
        show(button);
        saveOpenApp(appId);
    };

    var hide = function () {
        replaceBody();
        panel.hidden = true;
        panel.setAttribute('data-open', '');
        wrapper.classList.remove('lt-sideapp-open');
        markActive(null);
        announceLayoutChange();
    };

    var close = function () {
        hide();
        saveOpenApp('closed');
    };

    var toggle = function (appId) {
        if (panel.getAttribute('data-open') === appId) {
            close();
            return;
        }
        open(appId);
    };

    var limitOf = function (which) {
        return Number(panel.querySelector('.lt-sideapp-resizer').getAttribute('aria-value' + which));
    };

    var setWidth = function (width) {
        var resizer = panel.querySelector('.lt-sideapp-resizer');
        var clampedWidth = Math.round(Math.max(limitOf('min'), Math.min(limitOf('max'), width)));
        panel.style.setProperty('--lt-sideapp-w', clampedWidth + 'px');
        resizer.setAttribute('aria-valuenow', String(clampedWidth));

        clearTimeout(saveWidthTimer);
        saveWidthTimer = setTimeout(function () {
            saveState('sideApps.width', clampedWidth);
            announceLayoutChange();
        }, 300);
    };

    var initResizer = function () {
        var resizer = panel.querySelector('.lt-sideapp-resizer');

        resizer.addEventListener('pointerdown', function (event) {
            if (event.button !== 0) {
                return;
            }
            event.preventDefault();
            resizer.setPointerCapture(event.pointerId);
            document.body.classList.add('lt-sideapp-resizing');

            // The panel's right edge stays put while its left edge follows the pointer.
            var rightEdge = panel.getBoundingClientRect().right;
            var onMove = function (moveEvent) {
                setWidth(rightEdge - moveEvent.clientX);
            };
            var onUp = function () {
                document.body.classList.remove('lt-sideapp-resizing');
                resizer.removeEventListener('pointermove', onMove);
                resizer.removeEventListener('pointerup', onUp);
                resizer.removeEventListener('pointercancel', onUp);
            };

            resizer.addEventListener('pointermove', onMove);
            resizer.addEventListener('pointerup', onUp);
            resizer.addEventListener('pointercancel', onUp);
        });

        resizer.addEventListener('keydown', function (event) {
            var currentWidth = panel.getBoundingClientRect().width;
            var widths = {
                ArrowLeft: currentWidth + KEYBOARD_STEP,
                ArrowRight: currentWidth - KEYBOARD_STEP,
                Home: limitOf('min'),
                End: limitOf('max')
            };
            if (!(event.key in widths)) {
                return;
            }
            event.preventDefault();
            setWidth(widths[event.key]);
        });
    };

    var init = function () {
        panel = document.getElementById('lt-sideapp-panel');
        wrapper = document.querySelector('.mainwrapper');
        if (!panel || !wrapper) {
            return;
        }

        railButtons().forEach(function (button) {
            button.addEventListener('click', function () {
                toggle(button.getAttribute('data-sideapp'));
            });
        });
        panel.querySelector('.lt-sideapp-close').addEventListener('click', close);
        initResizer();
        trackPanelWidth();

        // The app the server rendered open: mount its body, nothing to save.
        var openButton = buttonOf(panel.getAttribute('data-open'));
        if (openButton && phoneScreen.matches) {
            hide();
        } else if (openButton) {
            wrapper.classList.add('lt-sideapp-open');
            mountBody(openButton);
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    return {
        open: open,
        close: close,
        toggle: toggle
    };
})();
