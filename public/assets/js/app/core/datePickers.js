// Defined once here, not inside the date picker inits: a function created inside an init keeps
// that init's scope (and its date inputs) alive, so every opened modal stayed in memory.
if (typeof Date.prototype.addDays !== 'function') {
    Date.prototype.addDays = function (days) {
        this.setDate(this.getDate() + days);
        return this;
    };
}

leantime.dateController = (function () {

    function getBaseDatePickerConfig(callback)
    {

        return {
            numberOfMonths: 1,
            dateFormat:  leantime.dateHelper.getFormatFromSettings("dateformat", "jquery"),
            dayNames: leantime.i18n.__("language.dayNames").split(","),
            dayNamesMin:  leantime.i18n.__("language.dayNamesMin").split(","),
            dayNamesShort: leantime.i18n.__("language.dayNamesShort").split(","),
            monthNames: leantime.i18n.__("language.monthNames").split(","),
            monthNamesShort: leantime.i18n.__("language.monthNamesShort").split(","),
            currentText: leantime.i18n.__("language.currentText"),
            closeText: leantime.i18n.__("language.closeText"),
            buttonText: leantime.i18n.__("language.buttonText"),
            isRTL: leantime.i18n.__("language.isRTL") === "true" ? 1 : 0,
            nextText: leantime.i18n.__("language.nextText"),
            prevText: leantime.i18n.__("language.prevText"),
            weekHeader: leantime.i18n.__("language.weekHeader"),
            firstDay: leantime.i18n.__("language.firstDayOfWeek"),
            // Readonly fields never open the calendar (single pickers too, not only ranges).
            beforeShow: function (input) {
                if (jQuery(input).attr('readonly')) {
                    return false;
                }
                // The day the calendar opens on when the picker can't read the field.
                return { defaultDate: getDate(input) };
            },
            onSelect: callback

        };
    }

    function getDate( element )
    {

        var dateFormat =  leantime.dateHelper.getFormatFromSettings("dateformat", "jquery");
        var date;

        // Pages can print a month in a way the picker can't read ("16 декабря 2026", it writes
        // "Декабрь"). Until the field changes, data-lt-date says which day that is.
        var printedDay = element.getAttribute ? element.getAttribute('data-lt-date') : null;
        if (printedDay && element.value === element.defaultValue) {
            return jQuery.datepicker.parseDate('yy-mm-dd', printedDay);
        }

        try {
            // With the names the picker writes; without them it knows only the English ones.
            date = jQuery.datepicker.parseDate(dateFormat, element.value, getBaseDatePickerConfig());
        } catch ( error ) {
            date = null;
            console.log(error);
        }

        return date;
    }

    var initDateRangePicker = function (fromElement, toElement, minDistance) {

        //Check for readonly status and disable datepicker if readonly
        jQuery.datepicker.setDefaults({
            beforeShow: function (i) {
                if (jQuery(i).attr('readonly')) {
                    return false;
                }
            }
        });

        var fromInput = jQuery(fromElement)[0];
        var toInput = jQuery(toElement)[0];

        // Never through the pickers' minDate and maxDate options: setting one rewrites the field, and
        // empties it when jQuery UI can't read the date in it.
        jQuery(fromElement).datepicker(getBaseDatePickerConfig()).on("change", function () {
            if (!toInput) {
                return;
            }
            var first = getDate(fromInput);
            var last = getDate(toInput);
            if (toInput.value === '' || (first && last && last < first)) {
                toInput.value = fromInput.value;
            }
        });

        var toConfig = getBaseDatePickerConfig();
        var openingTo = toConfig.beforeShow;
        // The limit is read when the calendar opens.
        toConfig.beforeShow = function (input) {
            var settings = openingTo(input);
            return settings && Object.assign(settings, { minDate: fromInput ? getDate(fromInput) : null });
        };

        jQuery(toElement).datepicker(toConfig).on("change", function () {
            var first = fromInput ? getDate(fromInput) : null;
            var last = getDate(toInput);
            if (first && last && last < first) {
                fromInput.value = toInput.value;
            }
        });
    };

    var initDatePicker = function (element, callback) {
        jQuery(element).datepicker(
            getBaseDatePickerConfig(callback)
        );
    }

    // forms.date-picker: init on render and after every htmx swap; a from/to pair (same
    // data-lt-date-range group inside the swapped root) becomes a range picker.
    var initComponents = function (root) {
        if (!root || !root.querySelectorAll) {
            return;
        }
        var inputs = Array.prototype.slice.call(root.querySelectorAll('input[data-lt-datepicker]:not(.hasDatepicker)'));
        if (root.matches && root.matches('input[data-lt-datepicker]:not(.hasDatepicker)')) {
            inputs.unshift(root);
        }

        var ranges = {};
        inputs.forEach(function (input) {
            var group = input.getAttribute('data-lt-date-range');
            if (!group) {
                initDatePicker(input);
                return;
            }
            ranges[group] = ranges[group] || {};
            ranges[group][input.getAttribute('data-lt-date-role')] = input;
        });

        Object.keys(ranges).forEach(function (group) {
            var pair = ranges[group];
            if (pair.from && pair.to) {
                initDateRangePicker(pair.from, pair.to);
                return;
            }
            // Half a pair in this swap: still a working date field.
            initDatePicker(pair.from || pair.to);
        });
    };

    htmx.onLoad(initComponents);
    // Content inserted outside an htmx swap (dialogs …): see leantime.initLoadedContent in app.js.
    document.addEventListener('lt:ui:content.loaded', function (event) { initComponents(event.detail.root); });

    // jQuery UI keeps a reference to every picker; release it when htmx removes the field.
    document.addEventListener('htmx:beforeCleanupElement', function (event) {
        var element = event.target;
        if (element && element.matches && element.matches('input[data-lt-datepicker].hasDatepicker')) {
            jQuery(element).datepicker('destroy');
        }
    });

    // Make public what you want to have public, everything else is private
    return {
        initDateRangePicker:initDateRangePicker,
        initDatePicker:initDatePicker,
        initComponents:initComponents,
        // The date typed in an input, in the user's format; null when it is empty or not a date.
        getDate:getDate,
        // The translated labels (day and month names, RTL, …) for a picker set up elsewhere,
        // e.g. the period picker's inline calendar.
        getBaseDatePickerConfig:getBaseDatePickerConfig,
    };

})();
