leantime.modals = (function () {

    // The URL of the modal currently open. Used to make the hashchange->openModal
    // path idempotent: a repeated hashchange pointing at the already-open modal
    // must NOT rebuild it. Rebuilding re-fetches and re-inserts the whole
    // .nyroModalCont, destroying any field the user is typing into (focus loss).
    var currentModalUrl = null;

    // Closing a modal used to always do location.reload() (#1809, #2969): slow, and it lost scroll
    // and board state. Now a modal that changed nothing closes without any refresh, and one that
    // did change data refreshes the page content in place (softReload). Anything unexpected falls
    // back to the full reload, as does LEAN_SOFT_RELOAD=false or a page marked data-full-reload.
    var modalChangedData = false;

    var isWriteMethod = function (method) {
        var verb = String(method || 'GET').toUpperCase();
        return verb !== 'GET' && verb !== 'HEAD' && verb !== 'OPTIONS';
    };

    var isModalOpen = function () {
        return typeof jQuery.nmTop === 'function' && !!jQuery.nmTop();
    };

    // Statistics scripts send reports to their own servers. Those change nothing in Leantime.
    var isOtherSite = function (url) {
        try {
            var origin = new URL(url, window.location.href).origin;
            return origin !== window.location.origin && origin !== new URL(leantime.appUrl, window.location.href).origin;
        } catch (error) {
            return false;
        }
    };

    var noteWriteWhileModalOpen = function (method, url) {
        if (isWriteMethod(method) && isModalOpen() && !isOtherSite(url)) {
            modalChangedData = true;
        }
    };

    // Every way the app writes data from inside a modal: htmx requests, jQuery ajax (which also
    // carries nyroModal's form posts), fetch (leantime.rpc / JSON-RPC) and plain form submits.
    document.addEventListener('htmx:beforeRequest', function (event) {
        var request = (event.detail && event.detail.requestConfig) || {};
        noteWriteWhileModalOpen(request.verb, request.path || '');
    });
    jQuery(document).ajaxSend(function (event, xhr, settings) {
        noteWriteWhileModalOpen(settings && settings.type, (settings && settings.url) || '');
    });
    if (typeof window.fetch === 'function') {
        var originalFetch = window.fetch;
        window.fetch = function (input, init) {
            var method = (init && init.method) || (input && typeof input === 'object' && input.method) || 'GET';
            // ltBackground: a POST that changes nothing on the page (the idle timeout's heartbeat).
            if (!(init && init.ltBackground)) {
                noteWriteWhileModalOpen(method, (input && input.url) || String(input));
            }
            return originalFetch.apply(this, arguments);
        };
    }
    document.addEventListener('submit', function (event) {
        if (event.target && event.target.closest && event.target.closest('.nyroModalCont')) {
            noteWriteWhileModalOpen(event.target.getAttribute('method') || 'GET');
        }
    }, true);

    // Listeners a page registers on document/window outlive its content. Record the ones page
    // scripts add (from inline scripts in the page content on the first load, and everything added
    // while an in-place refresh runs the page scripts) and remove them before the next refresh,
    // so refreshing does not stack up handlers (SlimSelect, Uppy, page inits, ...).
    var pageScopedListeners = [];
    var pageScriptRunDepth = 0;

    var isRunningPageScript = function () {
        if (pageScriptRunDepth > 0) {
            return true;
        }
        var script = document.currentScript;
        return !!(script && !script.src && script.closest
            && (script.closest('.primaryContent') || script.closest('#lt-page-scripts')));
    };

    // Page scripts mostly do their work in ready/DOMContentLoaded callbacks, which run after the
    // script itself finished (document.currentScript is gone by then). Run those callbacks as page
    // script too, so what they bind is recorded on the first page load as well.
    var asPageScriptCallback = function (callback) {
        return function () {
            pageScriptRunDepth++;
            try {
                return callback.apply(this, arguments);
            } finally {
                pageScriptRunDepth--;
            }
        };
    };

    var isInitEvent = function (type) {
        return type === 'DOMContentLoaded' || type === 'load';
    };

    [document, window].forEach(function (target) {
        var originalAdd = target.addEventListener;
        target.addEventListener = function (type, listener, options) {
            if (listener && isRunningPageScript()) {
                if (typeof listener === 'function' && isInitEvent(type)) {
                    listener = asPageScriptCallback(listener);
                }
                pageScopedListeners.push({ kind: 'dom', target: target, type: type, listener: listener, options: options });
            }
            return originalAdd.call(this, type, listener, options);
        };
    });

    // Handlers on elements inside .primaryContent go away with the content. Handlers on anything
    // else (document, window, the header and menus that layout components init from the scripts
    // stack) outlive a refresh, so the ones page scripts bind there are recorded for removal.
    var outlivesPageContent = function (elem) {
        if (elem === document || elem === window) {
            return true;
        }
        return !!(elem && elem.nodeType === 1 && elem.isConnected && !elem.closest('.primaryContent'));
    };

    if (jQuery && jQuery.event && typeof jQuery.event.add === 'function') {
        var originalJqueryAdd = jQuery.event.add;
        jQuery.event.add = function (elem, types, handler, data, selector) {
            if (isRunningPageScript() && outlivesPageContent(elem)) {
                pageScopedListeners.push({ kind: 'jquery', target: elem, types: types, handler: handler, selector: selector });
            }
            return originalJqueryAdd.apply(this, arguments);
        };
    }

    if (jQuery && jQuery.fn && typeof jQuery.fn.ready === 'function') {
        var originalReady = jQuery.fn.ready;
        jQuery.fn.ready = function (callback) {
            if (typeof callback === 'function' && isRunningPageScript()) {
                return originalReady.call(this, asPageScriptCallback(callback));
            }
            return originalReady.apply(this, arguments);
        };
    }

    var removePageScopedListeners = function () {
        pageScopedListeners.forEach(function (entry) {
            if (entry.kind === 'dom') {
                entry.target.removeEventListener(entry.type, entry.listener, entry.options);
            } else if (typeof entry.types === 'string' || (entry.types && typeof entry.types === 'object')) {
                jQuery(entry.target).off(entry.types, entry.selector || null, entry.handler);
            }
        });
        pageScopedListeners = [];
    };

    // Uppy instances register window listeners (online/offline) that only close() removes. The
    // to-do modal's file tab and the file pages create one each time they render, so close the
    // ones a modal created when it closes, and the page's ones before an in-place refresh.
    var uppyInstances = [];

    if (window.Uppy && typeof window.Uppy.Uppy === 'function') {
        var uppyNamespace = window.Uppy;
        var OriginalUppy = uppyNamespace.Uppy;
        var trackedNamespace = {};
        Object.keys(uppyNamespace).forEach(function (name) {
            trackedNamespace[name] = uppyNamespace[name];
        });
        trackedNamespace.Uppy = class extends OriginalUppy {
            constructor(options) {
                super(options);
                uppyInstances.push({ instance: this, scope: isModalOpen() ? 'modal' : 'page' });
            }
        };
        window.Uppy = trackedNamespace;
    }

    var isUppyIn = function (uppy, part) {
        var isIn = false;
        uppy.iteratePlugins(function (plugin) { isIn = isIn || (!!plugin.el && part.contains(plugin.el)); });
        return isIn;
    };

    // keptParts: elements that stay on the page, with a working uploader if they have one.
    var closeUppyInstances = function (scope, keptParts) {
        uppyInstances = uppyInstances.filter(function (entry) {
            if (entry.scope !== scope || (keptParts || []).some(function (part) { return isUppyIn(entry.instance, part); })) {
                return true;
            }
            try {
                if (typeof entry.instance.close === 'function') {
                    entry.instance.close();
                } else if (typeof entry.instance.destroy === 'function') {
                    entry.instance.destroy();
                }
            } catch (error) {
                console.warn('[Modal] Could not close an uploader', error);
            }
            return false;
        });
    };

    // htmx registers "from:body"/"from:document" triggers on body/document; their closures keep the
    // element (and its whole removed tree) alive until the event fires again. htmx cleans these up
    // when it swaps content itself, but not when content is removed otherwise (modal close, our
    // refresh), so do the same cleanup htmx does (deInitNode) before removing content.
    var cleanUpHtmx = function (root) {
        if (!root) {
            return;
        }
        var elements = [root].concat(Array.prototype.slice.call(root.querySelectorAll('*')));
        elements.forEach(function (element) {
            var internalData = element['htmx-internal-data'];
            if (!internalData) {
                return;
            }
            if (typeof htmx !== 'undefined') {
                htmx.trigger(element, 'htmx:beforeCleanupElement');
            }
            if (internalData.timeout) {
                clearTimeout(internalData.timeout);
            }
            if (internalData.webSocket) {
                internalData.webSocket.close();
            }
            if (internalData.sseEventSource) {
                internalData.sseEventSource.close();
            }
            (internalData.listenerInfos || []).forEach(function (info) {
                if (info.on) {
                    info.on.removeEventListener(info.trigger, info.listener);
                }
            });
            (internalData.onHandlers || []).forEach(function (handlerInfo) {
                element.removeEventListener(handlerInfo.event, handlerInfo.listener);
            });
            Object.keys(internalData).forEach(function (key) {
                delete internalData[key];
            });
        });
    };

    // Release widgets that register outside the content they belong to, so removed content can be
    // garbage collected: htmx triggers, rich-text editors, enhanced selects (panel on <body>), tippy. For page content we own
    // the whole subtree, so jQuery.cleanData also runs jQuery UI's remove hooks (sortable, datepicker).
    var releaseContent = function (root, withJqueryData) {
        if (!root) {
            return;
        }
        cleanUpHtmx(root);
        try {
            // Rich-text editors: the registry and editor plugins otherwise keep the removed DOM.
            if (leantime.tiptapController && leantime.tiptapController.registry
                && typeof leantime.tiptapController.registry.destroyWithin === 'function') {
                leantime.tiptapController.registry.destroyWithin(root);
            }
            // Enhanced selects mount their dropdown panel on <body>, outside the removed content.
            if (leantime.selectController) {
                leantime.selectController.destroyWithin(root);
            }
            root.querySelectorAll('*').forEach(function (element) {
                if (element._tippy) {
                    element._tippy.destroy();
                }
            });
            if (withJqueryData) {
                jQuery.cleanData([root].concat(Array.prototype.slice.call(root.querySelectorAll('*'))));
            }
        } catch (error) {
            console.warn('[Modal] Could not release removed content', error);
        }
    };

    // Chart.js keeps every chart in Chart.instances until destroy(); a chart whose canvas left the
    // page would keep that whole removed content alive.
    var destroyDetachedCharts = function () {
        if (!window.Chart || !window.Chart.instances) {
            return;
        }
        Object.keys(window.Chart.instances).forEach(function (key) {
            var chart = window.Chart.instances[key];
            if (chart && (!chart.canvas || !chart.canvas.isConnected)) {
                try {
                    chart.destroy();
                } catch (error) {
                    console.warn('[Modal] Could not destroy a chart', error);
                }
            }
        });
    };

    var runInlineScripts = function (container) {
        if (!container) {
            return;
        }
        container.querySelectorAll('script:not([src])').forEach(function (original) {
            var type = original.getAttribute('type');
            if (type && type !== 'text/javascript' && type !== 'module') {
                return; // templates, JSON data blocks, ...
            }
            var script = document.createElement('script');
            if (type) {
                script.type = type;
            }
            script.text = original.textContent;
            document.body.appendChild(script);
            script.remove();
        });
    };

    var canRefreshInPlace = function () {
        return leantime.softReloadEnabled !== false
            && !!document.querySelector('.primaryContent')
            && !document.querySelector('[data-full-reload]')
            && typeof window.fetch === 'function'
            && typeof window.DOMParser === 'function'
            && typeof htmx !== 'undefined';
    };

    /**
     * Swaps in the page content from a page the server just rendered: .primaryContent and the page's
     * init scripts (#lt-page-scripts), let htmx process the new content and re-run the page's inline
     * init scripts. Header, menu and the loaded bundles stay untouched, and so does the person's
     * place (core/pagePlace.js).
     *
     * @param {string} html  A whole page.
     * @param {{form: HTMLFormElement, values: Map}} [saved]  The form this page is the answer to, and
     *                                                        the values it was sent with.
     * @throws {Error} When this page can't be refreshed in place.
     */
    var showPage = function (html, saved) {
        var fetched = new DOMParser().parseFromString(html, 'text/html');
        var freshContent = fetched.querySelector('.primaryContent');
        if (!freshContent || fetched.querySelector('[data-full-reload]')) {
            throw new Error('page cannot be refreshed in place');
        }

        var newContent = document.importNode(freshContent, true);
        var oldContent = document.querySelector('.primaryContent');
        if (saved) {
            saved.refused = !!freshContent.querySelector('[data-lt-notification="error"]');
        }
        var place = leantime.pagePlace.remember(oldContent, saved);
        var findOpener = focusReturn && oldContent.contains(focusReturn)
            ? leantime.pagePlace.locator(oldContent, focusReturn)
            : null;
        var moveWaitingForms = waitingForms.map(function (waiting) { return formMover(waiting, oldContent); });
        // A form saved next to a part with its own content (the to-do open beside the To-Do list):
        // that part moves over as it is, with what is being typed in it.
        var kept = saved ? Array.prototype.filter.call(oldContent.querySelectorAll('[data-lt-keep-on-save][id]'), function (part) {
            var isIn = newContent.querySelector('#' + CSS.escape(part.id));
            if (isIn) {
                part.remove();
            }
            return !!isIn;
        }) : [];
        var pickedRow = oldContent.querySelector('.ticketRows.active[id]');
        releaseContent(oldContent, true);
        oldContent.replaceWith(newContent);
        moveWaitingForms.forEach(function (move) { move(newContent); });
        if (findOpener) {
            focusReturn = findOpener(newContent);
        }
        // The tab title can change too (a renamed project, board or doc).
        if (fetched.title) {
            document.title = fetched.title;
        }

        var currentScripts = document.getElementById('lt-page-scripts');
        var freshScripts = fetched.getElementById('lt-page-scripts');
        var newScripts = freshScripts ? document.importNode(freshScripts, true) : null;
        if (currentScripts && newScripts) {
            releaseContent(currentScripts, true);
            currentScripts.replaceWith(newScripts);
        }

        removePageScopedListeners();
        closeUppyInstances('page', kept);
        place.restoreFields(newContent);
        leantime.initLoadedContent(newContent);

        // Keep tracking until jQuery's (asynchronous) ready callbacks of these scripts ran.
        pageScriptRunDepth++;
        var listenerCountBefore = pageScopedListeners.length;
        try {
            runInlineScripts(newContent);
            runInlineScripts(newScripts);
            // Page inits that wait for DOMContentLoaded (e.g. calendars) run again. Only the
            // handlers these page scripts registered: re-dispatching the event globally would
            // re-run every bundle's DOMContentLoaded init and stack their listeners.
            pageScopedListeners.slice(listenerCountBefore).forEach(function (entry) {
                if (entry.kind === 'dom' && entry.target === document && entry.type === 'DOMContentLoaded') {
                    try {
                        var handler = entry.listener;
                        (typeof handler === 'function' ? handler : handler.handleEvent).call(document, new Event('DOMContentLoaded'));
                    } catch (initError) {
                        console.error('[Modal] Page init failed after in-place refresh', initError);
                    }
                }
            });
        } finally {
            setTimeout(function () {
                setTimeout(function () { pageScriptRunDepth--; }, 0);
            }, 0);
        }

        document.dispatchEvent(new CustomEvent('lt:ui:page.refreshed', { detail: { page: fetched, element: newContent } }));

        kept.forEach(function (part) { document.getElementById(part.id).replaceWith(part); });
        // Only now: a kept part can hold a chart.
        destroyDetachedCharts();
        if (kept.length > 0 && pickedRow) {
            // The row the kept part belongs to stays marked.
            jQuery('#' + CSS.escape(pickedRow.id)).addClass('active');
        }
        place.restoreView(newContent);
    };

    // The request for new page content that is on its way: { isSave, refreshAgain }.
    var pageRequest = null;

    // Forms sent while another save was on its way; they go one after the other, each with what was
    // in it when it was sent: { form, data, values }.
    var waitingForms = [];

    // The page around a waiting form is replaced: finds the form and its fields in the new page. What
    // it sends stays the same, except for a one-time token, which is different on each page.
    var formMover = function (waiting, oldContent) {
        var findForm = leantime.pagePlace.locator(oldContent, waiting.form);
        var fields = Array.from(waiting.values, function (entry) {
            return { find: leantime.pagePlace.locator(oldContent, entry[0]), value: entry[1] };
        });

        return function (newContent) {
            var form = findForm(newContent);
            if (!form) {
                return;
            }
            var oldToken = waiting.form.querySelector('[data-lt-form-token]');
            var newToken = form.querySelector('[data-lt-form-token]');
            if (oldToken && newToken) {
                waiting.data.delete(oldToken.name);
                waiting.data.append(newToken.name, newToken.value);
            }
            waiting.form = form;
            waiting.values = new Map(fields.map(function (field) {
                return [field.find(newContent), field.value];
            }).filter(function (entry) { return entry[0]; }));
        };
    };

    /**
     * Sends a request that is answered with this page. Its answer is only shown while nothing newer
     * was sent.
     *
     * @param {boolean} isSave
     * @param {function(object): Promise<Response>} send  Gets the headers to send.
     * @param {function(Response, string, ?Promise)} show  The last argument is set when the page
     *                                                     refreshes its own parts.
     * @param {function(Error)} onFailure
     */
    var requestPage = function (isSave, send, show, onFailure) {
        var request = { isSave: isSave, refreshAgain: false };
        pageRequest = request;

        // A page that shows a list in parts adds how much of it was loaded. A page that is made of
        // parts can refresh those itself: it cancels the event and puts a promise in ownRefresh.
        var headers = {};
        var refreshing = new CustomEvent('lt:ui:page.refreshing', {
            cancelable: !isSave,
            detail: { headers: headers, ownRefresh: null }
        });
        document.dispatchEvent(refreshing);
        var ownRefresh = refreshing.defaultPrevented ? Promise.resolve(refreshing.detail.ownRefresh) : null;
        if (!ownRefresh) {
            document.querySelector('.primaryContent').classList.add('lt-soft-reloading');
        }

        send(headers)
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.text().then(function (html) {
                    return pageRequest === request ? show(response, html, ownRefresh) : null;
                });
            })
            .catch(function (error) {
                if (pageRequest === request) {
                    onFailure(error);
                }
            })
            .finally(function () {
                if (pageRequest !== request) {
                    return;
                }
                pageRequest = null;
                var current = document.querySelector('.primaryContent');
                if (current) {
                    current.classList.remove('lt-soft-reloading');
                }
                if (waitingForms.length > 0) {
                    var next = waitingForms.shift();
                    saveInPlace(next);
                } else if (request.refreshAgain) {
                    softReload();
                }
            });
    };

    /**
     * Fetches the current page again and shows its new content in place.
     */
    var softReload = function () {
        if (!canRefreshInPlace()) {
            location.reload();
            return;
        }
        if (pageRequest) {
            pageRequest.refreshAgain = true;
            return;
        }

        requestPage(false, function (headers) {
            return fetch(window.location.pathname + window.location.search, { credentials: 'same-origin', headers: headers });
        }, function (response, html, ownRefresh) {
            if (response.redirected) {
                throw new Error('redirected');
            }
            if (!ownRefresh) {
                showPage(html);
                return null;
            }
            // The rest of the page (the help guide's steps) still takes over what changed.
            return ownRefresh.then(function () {
                document.dispatchEvent(new CustomEvent('lt:ui:page.refreshed', {
                    detail: { page: new DOMParser().parseFromString(html, 'text/html'), element: document.querySelector('.primaryContent') }
                }));
            });
        }, function (error) {
            console.warn('[Modal] In-place refresh failed, reloading the page', error);
            location.reload();
        });
    };

    /**
     * <form method="post" data-lt-save-in-place>: a form on a page (not in a dialog) that saves without
     * leaving the page. It posts what the browser would post, and the page it answers with is shown
     * in place: the message, the new data, and the person's place kept. For forms whose save comes
     * back to the same page.
     */
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !form.matches || !form.matches('form[data-lt-save-in-place]') || !canRefreshInPlace()) {
            return;
        }
        event.preventDefault();

        var sent = { form: form, data: dataOf(form, event.submitter), values: leantime.pagePlace.valuesOf(form) };
        if (pageRequest && pageRequest.isSave) {
            // Pressed twice: the first one counts. Another form waits its turn.
            var isKnown = pageRequest.form === form || waitingForms.some(function (waiting) { return waiting.form === form; });
            if (!isKnown) {
                waitingForms.push(sent);
            }
            return;
        }
        saveInPlace(sent);
    });

    // What the browser would send, with the pressed button.
    var dataOf = function (form, submitter) {
        var data = new FormData(form);
        if (submitter && submitter.name) {
            data.append(submitter.name, submitter.value);
        }
        return data;
    };

    var saveInPlace = function (sent) {
        var form = sent.form;
        // getAttribute: a field named "action" would hide the property.
        var action = form.getAttribute('action') || window.location.pathname + window.location.search;
        var saved = { form: form, values: sent.values };

        requestPage(true, function (headers) {
            return fetch(action, { method: 'POST', body: sent.data, credentials: 'same-origin', headers: headers });
        }, function (response, html) {
            var answeredFrom = new URL(response.url);
            // Some links to a page end in a slash (/users/editOwn/), its save comes back without.
            var pagePath = function (path) { return path.replace(/\/+$/, ''); };
            if (pagePath(answeredFrom.pathname) !== pagePath(window.location.pathname)) {
                // Another page, for example the sign-in page after the session ended.
                window.location.assign(response.url);
                return;
            }
            if (answeredFrom.search !== window.location.search) {
                history.replaceState(history.state, '', answeredFrom.pathname + answeredFrom.search + window.location.hash);
            }
            try {
                showPage(html, saved);
            } catch (error) {
                // Saved, but this page can't be shown in place.
                console.warn('[Modal] Could not show the saved page in place, reloading it', error);
                location.reload();
            }
        }, function (error) {
            // Everything typed is still there to try again.
            console.warn('[Modal] The form could not be saved', error);
            delete form.dataset.submitting;
            jQuery.growl({ message: leantime.i18n.__('short_notifications.not_saved'), style: 'error' });
        });
        pageRequest.form = form;
    };

    // After a modal closed: nothing changed -> no refresh; data changed -> refresh in place.
    var refreshAfterModalClose = function () {
        if (!modalChangedData) {
            return;
        }
        modalChangedData = false;
        softReload();
    };

    /**
     * <form method="post" data-lt-close-on-save>: a form in a dialog whose answer is a page, like
     * "Yes, delete". Instead of going to that page, show its message, close the dialog and refresh
     * the page behind it. The form is never sent again after the server may have done its work.
     */
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (event.defaultPrevented || !isModalOpen() || !form.matches || !form.matches('.nyroModalCont form[data-lt-close-on-save]')) {
            return;
        }
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') {
            return;
        }
        form.setAttribute('aria-busy', 'true');

        // The pressed button is part of what a browser sends ("del").
        var data = new FormData(form);
        if (event.submitter && event.submitter.name) {
            data.append(event.submitter.name, event.submitter.value);
        }

        var dialog = jQuery.nmTop();
        var notSaved = function (error) {
            console.warn('[Modal] The dialog could not be saved', error);
            form.removeAttribute('aria-busy');
            jQuery.growl({ message: leantime.i18n.__('short_notifications.not_saved'), style: 'error' });
        };

        fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) {
                return response.text().then(function (html) {
                    var page = new DOMParser().parseFromString(html, 'text/html');

                    if (!response.redirected) {
                        if (!response.ok) {
                            notSaved(new Error('HTTP ' + response.status));
                            return;
                        }
                        // Refused: the reason is waiting as a message. The dialog stays open.
                        form.removeAttribute('aria-busy');
                        leantime.showNotification();
                        return;
                    }
                    // Done, but this isn't a page to stay for (an error page, or signed out).
                    if (!response.ok || !page.querySelector('.primaryContent')) {
                        window.location.assign(response.url);
                        return;
                    }

                    var messages = document.createElement('div');
                    page.querySelectorAll('[data-lt-notification]').forEach(function (message) { messages.appendChild(message); });
                    runInlineScripts(messages);
                    if (jQuery.nmTop() === dialog) {
                        modalChangedData = true;
                        closeModal();
                    } else {
                        // Closed, or another dialog was opened while this was on its way.
                        softReload();
                    }
                });
            })
            .catch(notSaved);
    });

    // Dialog semantics for nyroModal, which has none of its own (it already closes on Escape):
    // the dialog role and its title, focus moved into it on open and back to what opened it on
    // close, and Tab kept inside while it is open.
    var modalOpener = null;
    // <body>'s children when the dialog opened: the page behind it. Pop-ups the dialog's content
    // opens later (editor popovers, emoji pickers, floating menus) are mounted on <body> too, but
    // they belong to the dialog, so Tab must work inside them.
    var describedDialog = null;
    var dialogTitleCount = 0;
    var pageBehindDialog = [];
    var FOCUSABLE = 'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

    var describeDialog = function (dialog) {
        if (!dialog) {
            return;
        }
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        if (describedDialog !== dialog) {
            describedDialog = dialog;
            pageBehindDialog = Array.prototype.filter.call(document.body.children, function (node) {
                return !node.contains(dialog);
            });
        }
        // The modal header's title; older dialogs only have a plain heading (given an id here).
        var title = dialog.querySelector('.lt-modal-title') || dialog.querySelector('h1, h2, h3, h4, h5, h6');
        if (title && !title.id) {
            title.id = 'lt-dialog-title-' + (++dialogTitleCount);
        }
        if (title) {
            dialog.setAttribute('aria-labelledby', title.id);
        } else {
            dialog.removeAttribute('aria-labelledby');
        }

        // Content reloads inside an open dialog keep the focus where the person is.
        if (!dialog.contains(document.activeElement)) {
            var start = dialog.querySelector('[autofocus]') || title || dialog;
            if (!start.hasAttribute('tabindex') && !start.matches(FOCUSABLE)) {
                start.setAttribute('tabindex', '-1');
            }
            start.focus({ preventScroll: true });
        }
    };

    // Focus in a pop-up the dialog opened: mounted on <body> after the dialog, so not part of the
    // page behind it.
    var inDialogPopup = function (element) {
        if (!element || element === document.body) {
            return false;
        }
        var top = element;
        while (top.parentElement && top.parentElement !== document.body) {
            top = top.parentElement;
        }
        return top.parentElement === document.body && pageBehindDialog.indexOf(top) === -1;
    };

    // nyroModal moves some of the dialog's own controls (the close button) out of .nyroModalCont
    // into siblings right after it (.nmReposition); they are part of the dialog.
    var dialogParts = function (dialog) {
        var parts = [dialog];
        for (var sibling = dialog.nextElementSibling; sibling; sibling = sibling.nextElementSibling) {
            if (sibling.classList.contains('nmReposition')) {
                parts.push(sibling);
            }
        }
        return parts;
    };

    var inDialog = function (dialog, element) {
        return dialogParts(dialog).some(function (part) {
            return part.contains(element);
        });
    };

    var focusables = function (dialog) {
        var found = [];
        dialogParts(dialog).forEach(function (part) {
            var candidates = part.matches(FOCUSABLE) ? [part] : [];
            candidates = candidates.concat(Array.prototype.slice.call(part.querySelectorAll(FOCUSABLE)));
            candidates.forEach(function (element) {
                if (element.getClientRects().length > 0) {
                    found.push(element);
                }
            });
        });
        return found;
    };

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Tab') {
            return;
        }
        var dialog = document.querySelector('.nyroModalCont[aria-modal="true"]');
        if (!dialog) {
            return;
        }
        if (!inDialog(dialog, document.activeElement) && inDialogPopup(document.activeElement)) {
            return; // Tab moves through the pop-up's own controls
        }
        var items = focusables(dialog);
        if (!items.length) {
            event.preventDefault();
            return;
        }
        var first = items[0];
        var last = items[items.length - 1];
        var inside = inDialog(dialog, document.activeElement);
        if (!inside) {
            event.preventDefault();
            first.focus();
        } else if (document.activeElement === dialog || document.activeElement.getAttribute('tabindex') === '-1') {
            // Focus on something focusable only by script (the title or the dialog itself, where
            // focus lands on open): it is the boundary both ways.
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    // Where the focus goes once a closing dialog is gone. An in-place refresh in the meantime points
    // it at the same link or button in the new content.
    var focusReturn = null;

    var returnFocus = function () {
        focusReturn = modalOpener;
        modalOpener = null;
        // After the close animation, when the dialog is gone.
        setTimeout(function () {
            var opener = focusReturn;
            focusReturn = null;
            if (!opener || !opener.isConnected) {
                return;
            }
            // An item of a menu that has closed since: back to the menu's button instead.
            if (opener.getClientRects().length === 0) {
                var menu = opener.closest('.dropdown-menu');
                opener = menu && menu.parentElement ? menu.parentElement.querySelector('[data-toggle="dropdown"]') : null;
            }
            if (opener && typeof opener.focus === 'function') {
                opener.focus({ preventScroll: true });
            }
        }, 400);
    };

    var setCustomModalCallback = function(callback) {
        if(typeof callback === 'function') {
            window.globalModalCallback = callback;
        }
    }
    var openModal = function () {

        var modalOptions = {
            sizes: {
                minW: 500,
                minH: 200
            },
            resizable: true,
            autoSizable: true,
            callbacks: {
                beforePostSubmit: function () {

                    jQuery(".showDialogOnLoad").show();

                    // Destroy Tiptap editors
                    if(window.leantime?.tiptapController?.registry) {
                        var count = window.leantime.tiptapController.registry.destroyAll();
                        if(count > 0) {
                            console.log('[Modal] Destroyed', count, 'Tiptap editor(s)');
                        }
                    }

                },
                beforeShowCont: function () {
                    jQuery(".showDialogOnLoad").show();

                    // Destroy Tiptap editors
                    if(window.leantime?.tiptapController?.registry) {
                        window.leantime.tiptapController.registry.destroyAll();
                    }

                },
                afterShowCont: function () {
                    describeDialog(document.querySelector('.nyroModalCont'));
                    jQuery(".formModal, .modal").nyroModal(modalOptions);
                    // Initialize Tiptap editors in modal (after small delay for DOM settlement)
                    setTimeout(function() {
                        if(window.leantime?.tiptapController?.initEditors) {
                            var modalContent = document.querySelector('.nyroModalCont');
                            if(modalContent) {
                                window.leantime.tiptapController.initEditors(modalContent);
                            }
                        }
                    }, 100);
                },
                beforeClose: function () {
                    currentModalUrl = null;
                    describedDialog = null;
                    returnFocus();
                    closeUppyInstances('modal');
                    // The modal content is removed after the close animation.
                    setTimeout(destroyDetachedCharts, 1000);
                    try{
                        history.pushState("", document.title, window.location.pathname + window.location.search);

                    }catch(error){
                        //Code to handle error comes here
                        console.log("Issue pushing history");
                    }

                    if(typeof window.globalModalCallback === 'function') {
                        // A custom callback belongs to the modal it was set for, later modals
                        // close normally again.
                        var customCallback = window.globalModalCallback;
                        window.globalModalCallback = undefined;
                        modalChangedData = false;
                        customCallback();
                    }else{
                        refreshAfterModalClose();
                    }
                }
            },
            titleFromIframe: true
        };

        var url = window.location.hash.substring(1);
        if(url.includes("showTicket")
            || url.includes("ideaDialog")
            || url.includes("articleDialog")) {
            // These detail modals are intentionally large on desktop. On
            // mobile/tablet (<1200px) the 1800px minimum makes them unusable,
            // so only apply it on desktop. CSS caps the container to ~95vw. #3088
            if (window.innerWidth >= 1200) {
                modalOptions.sizes.minW = 1800;
                modalOptions.sizes.minH = 1800;
            }
        }

        // Never let any modal's minimum width exceed the viewport on small
        // screens, otherwise it forces horizontal overflow. #3088
        if (window.innerWidth < 1200) {
            modalOptions.sizes.minW = Math.min(modalOptions.sizes.minW, window.innerWidth - 20);
        }

        //Ensure we have no trailing slash at the end.
        var baseUrl = leantime.appUrl.replace(/\/$/, '');

        var urlParts = url.split("/");
        if(urlParts.length>2 && urlParts[1] !== "tab") {
            var targetUrl = baseUrl+""+url;

            // Idempotency guard: if the modal for this exact URL is already open, a
            // repeated hashchange must NOT rebuild it — rebuilding destroys the DOM
            // (and any input the user is typing into), stealing focus.
            if (targetUrl === currentModalUrl && jQuery.nmTop()) {
                return;
            }
            currentModalUrl = targetUrl;

            // What had focus when the dialog opened (the link or menu item that opened it), unless
            // a dialog is already open and this one replaces it.
            if (!jQuery.nmTop || !jQuery.nmTop()) {
                var active = document.activeElement;
                modalOpener = active && active !== document.body ? active : null;
            }

            // Guard against nyroModal losing its jQuery registration between opens.
            // This can happen when the modal close/reinit cycle runs before the
            // document-ready wrapper in jquery.nyroModal.custom.js has re-fired.
            if (typeof jQuery.nmManual !== 'function') {
                console.warn('[Modal] jQuery.nmManual not available, retrying...');
                setTimeout(function() {
                    if (typeof jQuery.nmManual === 'function') {
                        jQuery.nmManual(targetUrl, modalOptions);
                    } else {
                        console.error('[Modal] jQuery.nmManual unavailable after retry — nyroModal may not be loaded.');
                    }
                }, 100);
                return;
            }
            jQuery.nmManual(targetUrl, modalOptions);
        }
    }

    var closeModal = function () {
        if( jQuery.nmTop()) {
            jQuery.nmTop().close();
        }
    }

    // Dialog content is not an htmx swap, so htmx never sets it up or cleans it up. A nyroModal
    // filter does both for every dialog, also the ones a page opens itself (jQuery.nmManual,
    // .nyroModal()).
    jQuery(document).ready(function () {
        var releaseDialog = function (dialog) {
            releaseContent(dialog.elts.cont && dialog.elts.cont[0], false);
        };
        jQuery.nmFilters({
            loadedContent: {
                is: function () {
                    return true;
                },
                // A form saved in the dialog: the answer is here and is about to replace what the dialog holds.
                filledContent: releaseDialog,
                afterShowCont: function (dialog) {
                    leantime.initLoadedContent(dialog.elts.cont[0]);
                },
                beforeClose: releaseDialog
            }
        });
    });

    return {
        openModal:openModal,
        setCustomModalCallback:setCustomModalCallback,
        closeModal:closeModal,
        softReload:softReload,
        // The beforeClose of dialogs a page opens with its own options (.nyroModal()).
        refreshAfterModalClose:refreshAfterModalClose,
        releaseContent:releaseContent

    };

})();

jQuery(document).ready(function() {
    leantime.modals.openModal();
});

window.addEventListener("hashchange", function () {
    leantime.modals.openModal();
});

// 'lt:ui:modal.close' is the canonical client event. The legacy names ('closeModal',
// 'HTMX.closemodal', 'Htmx.CloseModal') are kept for the migration window and also close a
// pre-existing gap: emitters used three different casings but only 'closeModal' had a listener.
var onCloseModalEvent = function (evt) {
    leantime.modals.closeModal();
};

window.addEventListener("lt:ui:modal.close", onCloseModalEvent);
window.addEventListener("closeModal", onCloseModalEvent);
window.addEventListener("HTMX.closemodal", onCloseModalEvent);
window.addEventListener("Htmx.CloseModal", onCloseModalEvent);

// A server response asks for the page's new content (HtmxUiEvents::UrlRefresh).
window.addEventListener("lt:ui:url.refresh", function () {
    leantime.modals.softReload();
});

