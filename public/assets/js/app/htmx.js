window.htmx = require('htmx.org');

// Global view transitions are intentionally OFF. With no hx-boost and no per-element
// view-transition-name scoping, htmx.config.globalViewTransitions=true wrapped EVERY partial
// swap in document.startViewTransition(), which snapshots and cross-fades the whole viewport —
// so the dashboard's ~22 widget swaps each repainted the entire page (heavy flicker, including
// the hovered element under the cursor). Opt in per swap instead, e.g.
// hx-swap="innerHTML transition:true" plus a scoped `view-transition-name` in CSS.
window.htmx.config.globalViewTransitions = false;

// No string-to-code evaluation: hx-on handlers, js: values and trigger filters would turn any
// htmx attribute that slips into rendered user content into script. Wire behaviour in JS instead.
window.htmx.config.allowEval = false;

// Favorite star: drop the spinner state once its toggle request finishes.
document.addEventListener('htmx:afterRequest', function (event) {
    var requestElement = event.detail && event.detail.elt;
    if (requestElement && requestElement.classList && requestElement.classList.contains('favoriteClick')) {
        requestElement.classList.remove('go');
    }
});

// Rows with a request of their own (comment reactions, project and milestone cards) load when they
// come into view: hx-trigger="intersect once". With data-lt-load-near they load 500px earlier, so
// they are there when somebody scrolls or tabs to them, and before the page is printed. Pixels, not
// percent: that would count from the size of each box around the row, and some are very long.
var nearObserver = 'IntersectionObserver' in window ? new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
        if (entry.isIntersecting) {
            nearObserver.unobserve(entry.target);
            window.htmx.trigger(entry.target, 'intersect');
        }
    });
}, { rootMargin: '500px 0px', scrollMargin: '500px 0px' }) : null;

document.addEventListener('htmx:afterProcessNode', function (event) {
    if (nearObserver && event.target instanceof Element && event.target.matches('[data-lt-load-near]')) {
        nearObserver.observe(event.target);
    }
});

// After the swap, not after the answer: a request that failed stays marked, so printing asks again.
document.addEventListener('htmx:afterSwap', function (event) {
    var loaded = event.detail && event.detail.target;
    if (loaded && loaded.removeAttribute) {
        loaded.removeAttribute('data-lt-load-near');
    }
});

// The browser copies the page for the printer right after this event, so only a request that waits
// for its answer is in time. Not longer than a few seconds: cards that are left print unfinished.
window.addEventListener('beforeprint', function () {
    var stopAt = Date.now() + 5000;
    // With a dialog open only the dialog is printed (print.css).
    var paper = document.querySelector('.nyroModalCont') || document;
    paper.querySelectorAll('[data-lt-load-near]').forEach(function (row) {
        var visible = row.checkVisibility ? row.checkVisibility() : row.offsetParent !== null;
        if (!visible || Date.now() > stopAt) {
            return;
        }
        var request = new XMLHttpRequest();
        request.open('GET', row.getAttribute('hx-get'), false);
        request.setRequestHeader('HX-Request', 'true');
        try {
            request.send();
        } catch (error) {
            return; // Offline: print what is there.
        }
        if (request.status !== 200 || !request.responseText.trim()) {
            return; // Empty is the answer after the session has ended.
        }
        var content = document.createElement('template');
        content.innerHTML = request.responseText;
        if (nearObserver) {
            nearObserver.unobserve(row);
        }
        if (row.getAttribute('hx-swap') === 'outerHTML') {
            var parent = row.parentElement;
            row.replaceWith(content.content);
            window.leantime.initLoadedContent(parent);
        } else {
            // Without its request: it is loaded, so scrolling to it later must not load it again.
            ['data-lt-load-near', 'hx-trigger', 'hx-get'].forEach(function (name) { row.removeAttribute(name); });
            row.replaceChildren(content.content);
            window.leantime.initLoadedContent(row);
        }
    });
});
