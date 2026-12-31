leantime.pluginWindow = (function () {
    'use strict';

    /*
     * The window about one plugin in the Store: its pictures, "Read more" and the team sizes.
     * Delegated, because the window's content arrives after the page.
     */
    var picturesOf = function (element) {
        return element.closest('[data-plugin-pictures]');
    };

    var shownPicture = function (pictures) {
        return Array.prototype.findIndex.call(pictures.querySelectorAll('[data-plugin-picture]'), function (picture) {
            return !picture.hidden;
        });
    };

    var showPicture = function (pictures, index) {
        var all = pictures.querySelectorAll('[data-plugin-picture]');
        var wanted = (index + all.length) % all.length;

        all.forEach(function (picture, position) {
            picture.hidden = position !== wanted;
        });
        pictures.querySelectorAll('[data-plugin-dot]').forEach(function (dot, position) {
            if (position === wanted) {
                dot.setAttribute('aria-current', 'true');
            } else {
                dot.removeAttribute('aria-current');
            }
        });

        var lightbox = pictures.querySelector('[data-plugin-lightbox]');
        if (!lightbox.open) {
            return;
        }

        var big = lightbox.querySelector('[data-plugin-lightbox-picture]');
        big.sizes = '96vw';
        big.srcset = all[wanted].srcset;
        big.src = all[wanted].getAttribute('src');
        big.alt = all[wanted].alt;
        lightbox.querySelector('[data-plugin-lightbox-caption]').textContent = all[wanted].getAttribute('data-caption');
        var place = lightbox.querySelector('[data-plugin-lightbox-position]');
        if (place) {
            place.textContent = place.getAttribute('data-text').replace('%1$d', wanted + 1).replace('%2$d', all.length);
        }
    };

    // Opens or closes what the button controls; returns whether it is open now.
    var toggle = function (button) {
        var target = document.getElementById(button.getAttribute('aria-controls'));
        target.hidden = !target.hidden;
        button.setAttribute('aria-expanded', target.hidden ? 'false' : 'true');

        return !target.hidden;
    };

    var pickSize = function (size) {
        var details = document.querySelector('[data-plugin-window]');
        var store = details.querySelector('[data-plugin-store]');
        var people = details.querySelector('[data-plugin-for]');

        size.parentElement.querySelectorAll('[data-plugin-size]').forEach(function (other) {
            if (other === size) {
                other.setAttribute('aria-current', 'true');
            } else {
                other.removeAttribute('aria-current');
            }
        });
        details.querySelector('[data-plugin-price]').textContent = size.getAttribute('data-price');
        people.textContent = people.getAttribute('data-text').replace('%s', size.getAttribute('data-plugin-size'));
        if (store) {
            // The same page in the store, with this size picked.
            var search = new URLSearchParams(store.search);
            search.set('attribute_pa_users', 'tier' + Number(size.getAttribute('data-plugin-size')));
            store.search = search.toString();
        }

        // The menu closes, so the focus goes back to what opened it.
        var opener = details.querySelector('.plugin-window-sizes .dropdown-toggle');
        setTimeout(function () {
            opener.focus();
        }, 0);
    };

    document.addEventListener('click', function (event) {
        var target = event.target.closest ? event.target.closest('[data-plugin-window] button, [data-plugin-lightbox], [data-plugin-size]') : null;
        if (!target) {
            return;
        }

        if (target.hasAttribute('data-plugin-dot')) {
            showPicture(picturesOf(target), Array.prototype.indexOf.call(target.parentElement.children, target));
        } else if (target.hasAttribute('data-plugin-enlarge')) {
            picturesOf(target).querySelector('[data-plugin-lightbox]').showModal();
            showPicture(picturesOf(target), shownPicture(picturesOf(target)));
        } else if (target.hasAttribute('data-plugin-lightbox-step')) {
            showPicture(picturesOf(target), shownPicture(picturesOf(target)) + Number(target.getAttribute('data-plugin-lightbox-step')));
        } else if (target.hasAttribute('data-plugin-lightbox-close') || (target === event.target && target.hasAttribute('data-plugin-lightbox'))) {
            // The X, or a click beside the picture.
            target.closest('[data-plugin-lightbox]').close();
        } else if (target.hasAttribute('data-plugin-more')) {
            var otherText = target.getAttribute('data-other-text');
            target.setAttribute('data-other-text', target.textContent);
            target.textContent = otherText;
            toggle(target);
        } else if (target.hasAttribute('data-plugin-install')) {
            var box = toggle(target) ? document.querySelector('#pluginWindowInstall input[type="text"]') : null;
            if (box) {
                box.focus();
            }
        } else if (target.hasAttribute('data-plugin-size')) {
            pickSize(target);
        }
    });

    // In the big picture: arrows for the next one, and Escape closes only the picture, not the window.
    document.addEventListener('keydown', function (event) {
        var lightbox = event.target.closest ? event.target.closest('[data-plugin-lightbox][open]') : null;
        if (!lightbox) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            lightbox.close();
        } else if ((event.key === 'ArrowRight' || event.key === 'ArrowLeft') && lightbox.querySelector('[data-plugin-lightbox-step]')) {
            event.preventDefault();
            event.stopPropagation();
            showPicture(picturesOf(lightbox), shownPicture(picturesOf(lightbox)) + (event.key === 'ArrowRight' ? 1 : -1));
        }
    }, true);

    return {};
})();
