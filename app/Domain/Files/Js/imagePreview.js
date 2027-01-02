leantime.imagePreview = (function () {
    'use strict';

    /*
     * The big picture of an image in a file list. A native dialog, because nyroModal shows one dialog
     * at a time: opening the picture there would replace the to-do whose Files tab it is in.
     * Delegated, because a to-do's content arrives after the page.
     */
    var IMAGE_TYPES = ['jpg', 'jpeg', 'png', 'gif', 'apng', 'webp', 'avif'];

    var open = function (link) {
        var name = link.textContent.trim();

        var closeButton = document.createElement('button');
        closeButton.type = 'button';
        closeButton.className = 'plugin-lightbox-close';
        closeButton.setAttribute('aria-label', leantime.i18n.__('buttons.close'));
        closeButton.innerHTML = '<i class="fa fa-xmark" aria-hidden="true"></i>';

        var picture = document.createElement('img');
        picture.src = link.href;
        picture.alt = name;

        var dialog = document.createElement('dialog');
        dialog.className = 'plugin-lightbox image-preview';
        dialog.setAttribute('aria-label', name);
        dialog.append(closeButton, picture);

        dialog.addEventListener('click', function (event) {
            // The X, or a click beside the picture.
            if (event.target === dialog || closeButton.contains(event.target)) {
                dialog.close();
            }
        });
        dialog.addEventListener('close', function () {
            dialog.remove();
        });

        document.body.appendChild(dialog);
        dialog.showModal();
    };

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a.imageLink[data-ext]') : null;
        if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey
            || IMAGE_TYPES.indexOf(link.getAttribute('data-ext').toLowerCase()) === -1) {
            return;
        }

        event.preventDefault();
        open(link);
    });

    // Escape closes only the picture, not the to-do behind it.
    document.addEventListener('keydown', function (event) {
        var dialog = event.key === 'Escape' ? document.querySelector('.image-preview[open]') : null;
        if (dialog) {
            event.preventDefault();
            event.stopPropagation();
            dialog.close();
        }
    }, true);

    return {};
})();
