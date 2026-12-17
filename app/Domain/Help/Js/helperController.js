leantime.helperController = (function () {

    var setDontShowAgain = function(module, dontShow) {
        if (dontShow) {
            leantime.helperRepository.updateUserModalSettings(module, true);
        } else {
            leantime.helperRepository.updateUserModalSettings(module, false);
        }
    };

    var closeModal = function() {
        leantime.modals.setCustomModalCallback(function(){});
        leantime.modals.closeModal();

    }

    /**
     * The tour of the current page, from the help guide. Kept for older callers; the guide's
     * "Show me around" button starts it too. Never starts on its own.
     */
    var startMenuTour = function () {
        return leantime.helpGuide ? leantime.helpGuide.startTour() : null;
    };

    var firstLoginModal = function () {

        jQuery(document).ready(function () {

            var onboardingModal = {
                sizes: {
                    minW: 700,
                    minH: 250
                },
                resizable: true,
                autoSizable: true,
                callbacks: {
                    afterShowCont: function () {
                        jQuery(".showDialogOnLoad").show();
                        jQuery(".onboardingModal").nyroModal(onboardingModal);
                    },
                    beforeClose: function () {

                        location.reload();
                    },
                }
            };

            jQuery(".onboardingModal").nyroModal(onboardingModal);

            jQuery.nmManual(
                leantime.appUrl + "/help/firstLogin",
                onboardingModal
            );
        });
    };

    //Functions
    var showHelperModal = function (module, minW, minH) {

        jQuery(document).ready(function () {
            jQuery.nmManual(
                leantime.appUrl + "/help/showOnboardingDialog?module=" + module,
                {sizes: {
                        minW: minW || 200,
                        minH: minH || 500,
                    },
                    resizable: true,
                    autoSizable: true,
                    callbacks: {
                        beforeShowCont: function () {
                            leantime.replaceSVGColors();
                        },
                        afterShowCont: function() {
                            htmx.process(".nyroModalCont");
                        }
                    }
                }
            );
        });

    };

    var hideAndKeepHidden = function (module) {

        leantime.helperRepository.updateUserModalSettings(module);
        leantime.modals.setCustomModalCallback(function(){});
        leantime.modals.closeModal();

    };

    return {
        showHelperModal: showHelperModal,
        hideAndKeepHidden: hideAndKeepHidden,
        setDontShowAgain: setDontShowAgain,
        closeModal:closeModal,
        startMenuTour: startMenuTour,
        firstLoginModal:firstLoginModal
    };
})();
