var leantime = leantime || {};

leantime.ticketsRepository = (function () {

    //Functions

    /**
     * Patch a single ticket via JSON-RPC. Returns the underlying promise so
     * callers can chain success/error handling. A write the server answers with
     * false rejects too.
     */
    function patchTicket(id, values) {
        return leantime.rpc('Tickets.Tickets.patchTicket', { id: id, values: values }).then(function (saved) {
            if (saved === false) {
                throw new Error(leantime.i18n.__("short_notifications.not_saved"));
            }
            return saved;
        });
    }

    /**
     * Shared failure handler for inline ticket updates (auth denied, validation, server error).
     * The JSON-RPC layer now rejects with the server's error message on denial/not-found, so
     * surface it to the user instead of failing silently.
     */
    function handlePatchError(id) {
        return function (error) {
            jQuery.growl({
                message: (error && error.message) ? error.message : leantime.i18n.__("short_notifications.not_saved"),
                style: "error"
            });
            console.error('Could not update ticket ' + id, error);
        };
    }

    var updateMilestoneDates = function (id, start, end, sortIndex) {

        let userDateFormat = leantime.dateHelper.getFormatFromSettings("dateformat", "luxon");
        let userTimeFormat = leantime.dateHelper.getFormatFromSettings("timeformat", "luxon");

        let editFrom = luxon.DateTime.fromSQL(start).toFormat(userDateFormat);
        let timeFrom = luxon.DateTime.fromSQL(start).toFormat(userTimeFormat);
        let editTo = luxon.DateTime.fromSQL(end).toFormat(userDateFormat);
        let timeTo = luxon.DateTime.fromSQL(end).toFormat(userTimeFormat);

        //This is easier for now and MVP. Later this needs to be refactored to reload the list of tickets async
        patchTicket(id, {
            editFrom: editFrom,
            editTo: editTo,
            timeFrom: timeFrom,
            timeTo: timeTo,
            sortIndex: sortIndex
        }).catch(handlePatchError(id));

    };

    var updateRemainingHours = function (id, remaining, callbackSuccess) {

        patchTicket(id, { hourRemaining: remaining })
            .then(function () { callbackSuccess(); })
            .catch(handlePatchError(id));

    };

    var updatePlannedHours = function (id, planhours, callbackSuccess) {

        patchTicket(id, { planHours: planhours })
            .then(function () { callbackSuccess(); })
            .catch(handlePatchError(id));

    };

    var updateDueDates = function (id, date, callbackSuccess) {

        patchTicket(id, { dateToFinish: date })
            .then(function () { callbackSuccess(); })
            .catch(handlePatchError(id));

    };

    // Both resolve to whether the date was saved.
    var updateEditFromDates = function (id, date, callbackSuccess) {

        return patchTicket(id, { editFrom: date })
            .then(function () { callbackSuccess(); return true; })
            .catch(function (error) { handlePatchError(id)(error); return false; });

    };

    var updateEditToDates = function (id, date, callbackSuccess) {

        return patchTicket(id, { editTo: date })
            .then(function () { callbackSuccess(); return true; })
            .catch(function (error) { handlePatchError(id)(error); return false; });

    };


    // Make public what you want to have public, everything else is private
    return {
        updateMilestoneDates: updateMilestoneDates,
        updateRemainingHours:updateRemainingHours,
        updatePlannedHours:updatePlannedHours,
        updateDueDates:updateDueDates,
        updateEditFromDates:updateEditFromDates,
        updateEditToDates:updateEditToDates

    };
})();
