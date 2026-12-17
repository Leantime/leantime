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
     * The opt-in menu tour: a few stops that say what each part of the navigation is for.
     * Started from the My Work banner or the help menu, never on its own. Finishing it ("Done")
     * also hides the My Work banner for good.
     */
    var startMenuTour = function () {
        var tour = leantime.tourFactory.startTour('menu');
        if (tour) {
            tour.on('complete', function () {
                if (document.getElementById('myWorkIntroBanner')) {
                    hideMyWorkBanner();
                }
            });
        }
        return tour;
    };

    var myWorkBannerCounted = false;

    /**
     * The intro banner on My Work. Counts the visit once per full page load (in-place refreshes
     * after a modal re-run page scripts in the same document, so they don't count).
     */
    var initMyWorkBanner = function () {
        if (myWorkBannerCounted || !document.getElementById('myWorkIntroBanner')) {
            return;
        }
        myWorkBannerCounted = true;

        leantime.rpc('Help.MyWorkBanner.recordVisit', {})
            .catch(function (e) { console.error('Could not count the My Work banner visit', e); });
    };

    /**
     * "×" on the My Work banner: hide it now and on every later visit.
     */
    var hideMyWorkBanner = function () {
        var banner = document.getElementById('myWorkIntroBanner');
        if (banner) {
            banner.remove();
        }

        leantime.rpc('Help.MyWorkBanner.hide', {})
            .catch(function (e) { console.error('Could not hide the My Work banner', e); });
    };

    // One listener for every "Show me around" (banner link, help menu): it outlives in-place
    // refreshes of the page content.
    jQuery(document).on('click', '[data-lt-start-menu-tour]', function (event) {
        event.preventDefault();
        startMenuTour();
    });

    jQuery(document).on('click', '[data-lt-hide-mywork-banner]', function (event) {
        event.preventDefault();
        hideMyWorkBanner();
    });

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
        initMyWorkBanner: initMyWorkBanner,
        hideMyWorkBanner: hideMyWorkBanner,
        firstLoginModal:firstLoginModal
    };
})();
