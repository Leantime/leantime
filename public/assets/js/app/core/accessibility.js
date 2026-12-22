/**
 * Accessibility Controller
 * Enhances custom JavaScript input components with proper ARIA attributes and keyboard support.
 * Enhanced selects get their ARIA from SlimSelect itself (see core/selects.js).
 *
 * @author Leantime Team
 * @copyright 2024 Leantime
 */

leantime.accessibilityController = (function () {

    /**
     * Enhance Datepickers with ARIA attributes
     */
    var enhanceDatepickerAccessibility = function() {
        jQuery('input.hasDatepicker').each(function() {
            var $input = jQuery(this);
            var inputId = $input.attr('id');
            var $label = jQuery('label[for="' + inputId + '"]');
            var labelText = $label.length ? $label.text().trim() : '';

            $input.attr({
                'role': 'textbox',
                'aria-label': labelText || leantime.i18n.__('label.select_date'),
                'aria-describedby': inputId + '-help'
            });

            // Add help text if doesn't exist
            if (inputId && !jQuery('#' + inputId + '-help').length) {
                $input.after(
                    '<span id="' + inputId + '-help" class="sr-only">' +
                    leantime.i18n.__('text.date_input_help') +
                    '</span>'
                );
            }
        });

        // Enhance datepicker widget when it opens
        jQuery(document).off('.ltDatepickerA11y').on('focus.ltDatepickerA11y', 'input.hasDatepicker', function() {
            setTimeout(function() {
                var $widget = jQuery('#ui-datepicker-div');
                if ($widget.is(':visible')) {
                    $widget.attr({
                        'role': 'dialog',
                        'aria-label': leantime.i18n.__('label.choose_date'),
                        'aria-modal': 'true'
                    });
                }
            }, 100);
        });
    };

    /**
     * Fix time picker label associations
     */
    var fixTimepickerLabels = function() {
        jQuery('input[type="time"]').each(function() {
            var $timeInput = jQuery(this);
            var id = $timeInput.attr('id');

            if (!id) {
                return;
            }

            // If no label exists, create ARIA label from context (an explicit aria-label wins)
            if (!jQuery('label[for="' + id + '"]').length && !$timeInput.attr('aria-label')) {
                var labelText = leantime.i18n.__('label.time');

                // Try to infer from nearby elements (legacy .form-group rows and forms.field)
                var $prevLabel = $timeInput.closest('.form-group, .lt-field').find('label').first();
                if ($prevLabel.length) {
                    labelText = leantime.i18n.__('label.field_time').replace('%s', function () { return $prevLabel.text().trim(); });
                }

                $timeInput.attr('aria-label', labelText);
            }
        });
    };

    /**
     * Make kanban cards keyboard accessible
     */
    var enhanceKanbanCardAccessibility = function() {
        jQuery('.ticketBox').each(function() {
            var $card = jQuery(this);

            if (!$card.attr('tabindex')) {
                $card.attr('tabindex', '0');
            }

            var headline = $card.find('.ticketHeadline').text().trim();
            if (headline) {
                $card.attr({
                    'role': 'article',
                    'aria-label': leantime.i18n.__('label.task_aria').replace('%s', function () { return headline; })
                });
            }

            // Make card clickable with keyboard (only if not already bound)
            if (!$card.data('keyboard-bound')) {
                $card.on('keydown', function(e) {
                    // Only handle Enter/Space if the card itself has focus
                    // Don't intercept events from interactive children (dropdowns, buttons, links, inputs)
                    var $target = jQuery(e.target);

                    // Check if the target is an interactive element
                    var isInteractive = $target.is('a, button, input, select, textarea, [role="button"], [tabindex]') ||
                                       $target.closest('.dropdown-toggle, .ticketDropdown, .inlineDropDownContainer').length > 0;

                    // Only handle the event if the card itself was focused and not an interactive child
                    if ((e.key === 'Enter' || e.key === ' ') && !isInteractive && e.target === this) {
                        e.preventDefault();
                        var $link = $card.find('a').first();
                        if ($link.length) {
                            $link[0].click();
                        }
                    }
                });
                $card.data('keyboard-bound', true);
            }
        });
    };

    // Font Awesome icons are letters in an icon font, so they end up in the name of the link or
    // button they sit in, or are read on their own. An icon that says nothing itself (no name,
    // title or tooltip of its own) is hidden from screen readers. Many come from the language
    // files ("<i class='fa fa-list'></i> List"), so this runs on the page and not per template.
    var iconSelector = ['fa', 'fas', 'far', 'fab', 'fa-solid', 'fa-regular', 'fa-brands'].map(function (style) {
        return 'i.' + style + ', span.' + style;
    }).join(', ');
    var ownName = '[aria-hidden], [aria-label], [aria-labelledby], [title], [role], [tabindex], [data-tippy-content]';

    var hideDecorativeIcons = function(root) {
        if (!root || !root.querySelectorAll) {
            return;
        }
        root.querySelectorAll(iconSelector).forEach(function(icon) {
            if (icon.matches(ownName) || icon.textContent.trim() !== '') {
                return;
            }
            // A link or button with only this icon and no name keeps it: something to find it by.
            var control = icon.closest('a, button, [role="button"], [tabindex]');
            if (control && !control.matches('[aria-label], [aria-labelledby], [title]') && control.textContent.trim() === '' && !control.querySelector('img[alt]:not([alt=""])')) {
                return;
            }
            icon.setAttribute('aria-hidden', 'true');
        });
    };
    htmx.onLoad(hideDecorativeIcons);
    // Content inserted outside an htmx swap (dialogs …): see leantime.initLoadedContent in app.js.
    document.addEventListener('lt:ui:content.loaded', function(event) { hideDecorativeIcons(event.detail.root); });
    // A dialog save swaps the page content in place (modals.softReload) without an htmx swap.
    document.addEventListener('lt:ui:page.refreshed', function() { hideDecorativeIcons(document); });

    /**
     * Initialize all accessibility enhancements
     */
    var init = function() {
        // Run immediately on page load
        enhanceDatepickerAccessibility();
        fixTimepickerLabels();
        enhanceKanbanCardAccessibility();

        // Re-run when new content is loaded (HTMX, modals, etc.)
        jQuery(document).on('htmx:afterSwap shown.bs.modal', function() {
            setTimeout(function() {
                enhanceDatepickerAccessibility();
                fixTimepickerLabels();
                enhanceKanbanCardAccessibility();
            }, 100);
        });

    };

    // Public API
    return {
        init: init,
        enhanceDatepickerAccessibility: enhanceDatepickerAccessibility,
        fixTimepickerLabels: fixTimepickerLabels,
        enhanceKanbanCardAccessibility: enhanceKanbanCardAccessibility
    };

})();

// Initialize on page load
jQuery(document).ready(function() {
    leantime.accessibilityController.init();
});
