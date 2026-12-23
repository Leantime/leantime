/**
 * Tiptap Mention Extension for Leantime
 *
 * Provides @mentions functionality with user autocomplete
 */

const Mention = require('@tiptap/extension-mention').default;
const { PluginKey } = require('@tiptap/pm/state');
const { mergeAttributes } = require('@tiptap/core');

/**
 * Extended Mention extension that outputs data-tagged-user-id for backend notifications
 */
const LeantimeMention = Mention.extend({
    // Render as <a> tag with data-tagged-user-id attribute for backend processing
    renderHTML: function(props) {
        var node = props.node;
        var HTMLAttributes = props.HTMLAttributes;

        return [
            'a',
            mergeAttributes(
                { 'data-tagged-user-id': node.attrs.id },
                this.options.HTMLAttributes,
                HTMLAttributes
            ),
            '@' + node.attrs.label
        ];
    },

    // Parse mentions from existing HTML (both legacy format and current format)
    parseHTML: function() {
        return [
            {
                tag: 'a[data-tagged-user-id]',
                getAttrs: function(element) {
                    return {
                        id: element.getAttribute('data-tagged-user-id'),
                        label: element.textContent.replace(/^@/, '')
                    };
                }
            },
            {
                tag: 'a.userMention[data-tagged-user-id]',
                getAttrs: function(element) {
                    return {
                        id: element.getAttribute('data-tagged-user-id'),
                        label: element.textContent.replace(/^@/, '')
                    };
                }
            },
            {
                tag: 'span[data-type="mention"]',
                getAttrs: function(element) {
                    return {
                        id: element.getAttribute('data-id'),
                        label: element.getAttribute('data-label') || element.textContent.replace(/^@/, '')
                    };
                }
            }
        ];
    }
});

/**
 * Fetch users from the API based on query
 */
function fetchUsers(query) {
    return new Promise(function(resolve, reject) {
        // Only an @ so far: ask for everyone. The API reads an empty text as null and refuses it,
        // so the query is left out.
        leantime.rpc('Users.Users.searchProjectUsers', query ? { query: query } : {})
        .then(function(data) {
            // Transform API response to mention format
            var users = (data || []).map(function(user) {
                return {
                    id: user.id,
                    label: (user.firstname + ' ' + user.lastname).trim(),
                    email: user.username || user.email,
                    profileId: user.profileId || null
                };
            });
            resolve(users);
        })
        .catch(function(error) {
            console.error('[Mention] Error fetching users:', error);
            resolve([]);
        });
    });
}

/**
 * Create the suggestion dropdown popup
 */
function createSuggestionPopup() {
    var popup = document.createElement('div');
    popup.className = 'tiptap-mention-popup';
    popup.style.display = 'none';
    document.body.appendChild(popup);
    return popup;
}

/**
 * Render suggestion items in the popup
 */
function renderSuggestionItems(items, popup, selectedIndex, onSelect) {
    if (items.length === 0) {
        popup.innerHTML = '<div class="tiptap-mention-popup__empty">' + leantime.i18n.__('tiptap.mention.no_users') + '</div>';
        return;
    }

    var html = items.map(function(item, index) {
        var activeClass = index === selectedIndex ? 'tiptap-mention-popup__item--active' : '';
        var initials = getInitials(item.label);

        return '<div class="tiptap-mention-popup__item ' + activeClass + '" data-index="' + index + '">' +
            '<div class="tiptap-mention-popup__avatar">' + initials + '</div>' +
            '<div class="tiptap-mention-popup__info">' +
                '<div class="tiptap-mention-popup__name">' + escapeHtml(item.label) + '</div>' +
                '<div class="tiptap-mention-popup__email">' + escapeHtml(item.email || '') + '</div>' +
            '</div>' +
        '</div>';
    }).join('');

    popup.innerHTML = html;

    // Add click handlers
    var itemElements = popup.querySelectorAll('.tiptap-mention-popup__item');
    itemElements.forEach(function(el) {
        el.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            var index = parseInt(el.getAttribute('data-index'), 10);
            if (items[index]) {
                onSelect(items[index]);
            }
        });
    });
}

/**
 * Get initials from a name
 */
function getInitials(name) {
    if (!name) return '?';
    var parts = name.trim().split(/\s+/);
    if (parts.length === 1) {
        return parts[0].charAt(0).toUpperCase();
    }
    return (parts[0].charAt(0) + parts[parts.length - 1].charAt(0)).toUpperCase();
}

/**
 * Escape HTML to prevent XSS
 */
function escapeHtml(text) {
    if (!text) return '';
    var div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

/**
 * Position the popup near the cursor
 */
function positionPopup(popup, clientRect) {
    if (!clientRect) {
        popup.style.display = 'none';
        return;
    }

    var popupHeight = popup.offsetHeight || 200;
    var popupWidth = popup.offsetWidth || 280;
    var viewportHeight = window.innerHeight;
    var viewportWidth = window.innerWidth;

    // The popup is position: fixed, so clientRect (viewport-relative) is used directly
    // without adding scroll offsets.
    var top = clientRect.bottom + 4;
    var left = clientRect.left;

    // Flip above the caret if it would overflow the bottom of the viewport.
    if (top + popupHeight > viewportHeight) {
        top = clientRect.top - popupHeight - 4;
    }

    // Keep within horizontal viewport bounds.
    if (left + popupWidth > viewportWidth) {
        left = viewportWidth - popupWidth - 8;
    }

    if (left < 0) {
        left = 8;
    }

    popup.style.top = top + 'px';
    popup.style.left = left + 'px';
    popup.style.display = 'block';
}

/**
 * Create the configured Mention extension
 */
function createMentionExtension() {
    var popup = null;
    var currentItems = [];
    var selectedIndex = 0;
    var commandRef = null;
    var pluginKey = new PluginKey('mentionSuggestion');

    // Every letter after the @ asks the server again. The answers can come back in any order, or
    // after the mention is finished, and Tiptap hands each of them the props of the newest letter.
    // So the list is drawn once per letter, when the newest letter's own answer is in.
    var asked = 0;
    var answer = { request: 0, users: [] };
    var shown = 0;

    function showItems(props) {
        var state = props.editor.isDestroyed ? null : pluginKey.getState(props.editor.state);

        if (!state || !state.active || answer.request !== asked || shown === asked) {
            return;
        }

        shown = asked;

        if (!popup) {
            popup = createSuggestionPopup();
        }

        selectedIndex = 0;
        currentItems = answer.users;
        commandRef = props.command;

        renderSuggestionItems(currentItems, popup, selectedIndex, selectItem);
        positionPopup(popup, props.clientRect ? props.clientRect() : null);
    }

    function selectItem(item) {
        if (commandRef && item) {
            commandRef({ id: item.id, label: item.label });
        }
    }

    return LeantimeMention.configure({
        HTMLAttributes: {
            class: 'tiptap-mention',
        },
        suggestion: {
            char: '@',
            pluginKey: pluginKey,
            allowSpaces: false,
            startOfLine: false,

            items: function(props) {
                var query = props.query || '';
                var request = ++asked;
                return fetchUsers(query).then(function(users) {
                    // Filter by query client-side as well for faster results
                    if (query) {
                        var lowerQuery = query.toLowerCase();
                        users = users.filter(function(user) {
                            return user.label.toLowerCase().includes(lowerQuery) ||
                                (user.email && user.email.toLowerCase().includes(lowerQuery));
                        });
                    }
                    users = users.slice(0, 10);

                    if (request === asked) {
                        answer = { request: request, users: users };
                    }

                    return users;
                });
            },

            render: function() {
                return {
                    // A letter's answer can arrive before the one for the @ itself, so either call
                    // can be the first to show the list.
                    onStart: showItems,
                    onUpdate: showItems,

                    onKeyDown: function(props) {
                        // No list on screen (not loaded yet, or closed with Escape): the keys belong to the text.
                        if (!popup || popup.style.display === 'none') {
                            return false;
                        }

                        var event = props.event;

                        if (event.key === 'ArrowDown') {
                            event.preventDefault();
                            selectedIndex = (selectedIndex + 1) % currentItems.length;
                            renderSuggestionItems(currentItems, popup, selectedIndex, selectItem);
                            return true;
                        }

                        if (event.key === 'ArrowUp') {
                            event.preventDefault();
                            selectedIndex = (selectedIndex - 1 + currentItems.length) % currentItems.length;
                            renderSuggestionItems(currentItems, popup, selectedIndex, selectItem);
                            return true;
                        }

                        if (event.key === 'Enter' || event.key === 'Tab') {
                            event.preventDefault();
                            if (currentItems[selectedIndex]) {
                                selectItem(currentItems[selectedIndex]);
                            }
                            return true;
                        }

                        if (event.key === 'Escape') {
                            event.preventDefault();
                            if (popup) {
                                popup.style.display = 'none';
                            }
                            return true;
                        }

                        return false;
                    },

                    onExit: function() {
                        if (popup) {
                            popup.style.display = 'none';
                        }
                        currentItems = [];
                        selectedIndex = 0;
                        commandRef = null;
                        shown = 0;
                    },
                };
            },
        },
    });
}

// Export for use in main module
module.exports = {
    createMentionExtension: createMentionExtension,
    fetchUsers: fetchUsers
};
