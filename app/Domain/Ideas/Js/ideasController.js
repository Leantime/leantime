leantime.ideasController = (function () {

    var closeModal = false;

    //Variables
    var canvasoptions = function () {
        return {
            sizes: {
                minW: 700,
                minH: 1000,
            },
            resizable: true,
            autoSizable: true,
            callbacks: {
                beforeShowCont: function () {
                    jQuery(".showDialogOnLoad").show();
                    if (closeModal == true) {
                        closeModal = false;
                        leantime.modals.closeModal();
                    }
                },
                afterShowCont: function () {

                    jQuery(".ideaModal, #commentForm, .leanCanvasMilestone .deleteMilestone").nyroModal(canvasoptions());

                },
                beforeClose: function () {
                    leantime.modals.refreshAfterModalClose();
                }
            }
        }
    };

    //Functions

    var _initModals = function () {
        jQuery(".ideaModal, #commentForm, .leanCanvasMilestone .deleteMilestone").nyroModal(canvasoptions());
    };

    var openModalManually = function (url) {
        jQuery.nmManual(url, canvasoptions);
    };

    var wallOptions = {
        itemSelector: '.ticketBox',
        columnWidth: 260,
        isResizable: true
    };

    var arrivingIdeas = null;

    /**
     * Gives every idea its place on the wall while the page is still arriving, so the ideas never stand
     * in one long column first and jump. Runs until initMasonryWall takes over. An observer runs before
     * the browser paints what just arrived.
     *
     * @param {HTMLElement} grid The wall
     */
    var placeIdeasAsTheyArrive = function (grid) {
        var $grid = jQuery(grid).packery(jQuery.extend({ layoutInstant: true }, wallOptions));

        arrivingIdeas = new MutationObserver(function () {
            $grid.packery('reloadItems');
            $grid.packery('layout');
        });
        arrivingIdeas.observe(grid, { childList: true });
    };

    /**
     * Waits for the wall while the page arrives. This file loads in the head, before the wall is there.
     */
    var watchForWall = function () {
        if (document.readyState !== 'loading' || !/\/ideas\/showBoards/i.test(window.location.pathname)) {
            return;
        }

        var arrivingPage = new MutationObserver(function () {
            var grid = document.getElementById('ideaMason');
            if (grid) {
                arrivingPage.disconnect();
                placeIdeasAsTheyArrive(grid);
            }
        });
        arrivingPage.observe(document.documentElement, { childList: true, subtree: true });
        document.addEventListener('DOMContentLoaded', function () { arrivingPage.disconnect(); });
    };

    watchForWall();

    var initMasonryWall = function () {

        if (arrivingIdeas) {
            arrivingIdeas.disconnect();
            arrivingIdeas = null;
        }

        var $grid = jQuery('#ideaMason').packery(wallOptions);
        $grid.packery('option', { layoutInstant: undefined }); // from here on, ideas glide to a new place

        $grid.imagesLoaded().progress(function () {
            $grid.packery('layout');
        });

        var $items = $grid.find('.ticketBox').draggable({
            start: function (event, ui) {
                ui.helper.addClass('tilt');
                tilt_direction(ui.helper);
            },
            stop: function (event, ui) {
                ui.helper.removeClass("tilt");
                jQuery("html").unbind('mousemove', ui.helper.data("move_handler"));
                ui.helper.removeData("move_handler");
            },
        });

        function tilt_direction(item)
        {
            var left_pos = item.position().left,
                move_handler = function (e) {
                    if (e.pageX >= left_pos) {
                        item.addClass("right");
                        item.removeClass("left");
                    } else {
                        item.addClass("left");
                        item.removeClass("right");
                    }
                    left_pos = e.pageX;
                };
            jQuery("html").bind("mousemove", move_handler);
            item.data("move_handler", move_handler);
        }
        // bind drag events to Packery
        $grid.packery('bindUIDraggableEvents', $items);

        function orderItems()
        {
            var ideaSort = [];

            var itemElems = $grid.packery('getItemElements');
            jQuery(itemElems).each(function ( i, itemElem ) {
                var sortIndex = i + 1;
                var ideaId = jQuery(itemElem).attr("data-value");
                ideaSort.push({"id":ideaId, "sortIndex":sortIndex});
            });

            leantime.rpc('Ideas.Ideas.reorderIdeas', { payload: ideaSort })
                .catch(function (e) { console.error('Could not reorder ideas', e); });
        }


        $grid.on('dragItemPositioned',orderItems);
    };

    var initBoardControlModal = function () {


    };

    var initWallImageModals = function () {

        jQuery('.mainIdeaContent img').each(function () {
            jQuery(this).wrap("<a href='" + jQuery(this).attr("src") + "' class='imageModal'></a>");
        });

        jQuery(".imageModal").nyroModal();

    };


    var toggleMilestoneSelectors = function (trigger) {
        if (trigger == 'existing') {
            jQuery('#newMilestone, #milestoneSelectors').hide('fast');
            jQuery('#existingMilestone').show();
            _initModals();
        }
        if (trigger == 'new') {
            jQuery('#newMilestone').show();
            jQuery('#existingMilestone, #milestoneSelectors').hide('fast');
            _initModals();
        }

        if (trigger == 'hide') {
            jQuery('#newMilestone, #existingMilestone').hide('fast');
            jQuery('#milestoneSelectors').show('fast');
        }
    };

    var setCloseModal = function () {
        closeModal = true;
    };

    // Legacy chip binder, kept only for plugin pages (StrategyPro, Whiteboards) that still render the old
    // chip markup. Core chips are <x-global::forms.chip> and are handled by core/chips.js.
    var initUserDropdown = function () {

        jQuery("body").on(
            "click",
            ".userDropdown .dropdown-menu a",
            function () {
                if (jQuery(this).closest("[data-lt-chip]").length) {
                    return;
                }

                var dataValue = jQuery(this).attr("data-value").split("_");
                var dataLabel = jQuery(this).attr('data-label');

                if (dataValue.length == 3) {
                    var canvasId = dataValue[0];
                    var userId = dataValue[1];
                    var profileImageId = dataValue[2];

                    leantime.rpc('Ideas.Ideas.patchIdeaItem', { id: canvasId, params: { author: userId } })
                        .then(function (success) {
                            if (! success) { return; }
                            jQuery("#userDropdownMenuLink" + canvasId + " span.text span#userImage" + canvasId + " img").attr("src", leantime.appUrl + "/users/profileImage/" + encodeURIComponent(userId));

                            jQuery.growl({message: leantime.i18n.__("short_notifications.user_updated")});
                        })
                        .catch(function (e) { console.error('Could not update idea author', e); });
                }
            }
        );
    };

    // Legacy chip binder, kept only for plugin pages (StrategyPro, Whiteboards) that still render the old
    // chip markup. Core chips are <x-global::forms.chip> and are handled by core/chips.js.
    var initStatusDropdown = function () {

        jQuery("body").on(
            "click",
            ".statusDropdown .dropdown-menu a",
            function () {
                if (jQuery(this).closest("[data-lt-chip]").length) {
                    return;
                }

                var dataValue = jQuery(this).attr("data-value").split("_");
                var dataLabel = jQuery(this).attr('data-label');

                if (dataValue.length == 3) {
                    var canvasItemId = dataValue[0];
                    var status = dataValue[1];
                    var statusClass = dataValue[2];


                    leantime.rpc('Ideas.Ideas.patchIdeaItem', { id: canvasItemId, params: { box: status } })
                        .then(function (success) {
                            if (! success) { return; }
                            jQuery("#statusDropdownMenuLink" + canvasItemId + " span.text").text(dataLabel);
                            jQuery("#statusDropdownMenuLink" + canvasItemId).removeClass().addClass("" + statusClass + " dropdown-toggle f-left status ");
                            jQuery.growl({message: leantime.i18n.__("short_notifications.status_updated")});
                        })
                        .catch(function (e) { console.error('Could not update idea status', e); });
                }
            }
        );

    };


    var setKanbanHeights = function () {

        var maxHeight = 0;

        // A floor, not a fixed height: columns must grow with their cards. A fixed height made
        // a long column's cards spill out of the container (#2258); the floor keeps empty columns
        // tall enough to drop into.
        var height = jQuery("html").height() - 320;
        jQuery("#sortableIdeaKanban .column .contentInner").css("min-height", height);

    };

    var initIdeaKanban = function (statusList) {

        jQuery("#sortableIdeaKanban").disableSelection();

        jQuery("#sortableIdeaKanban .ticketBox").hover(function () {
            jQuery(this).css("background", "var(--kanban-card-hover)");
        },function () {
            jQuery(this).css("background", "var(--kanban-card-bg)");
        });

        jQuery("#sortableIdeaKanban .contentInner").sortable({
            connectWith: ".contentInner",
            items: "> .moveable",
            tolerance: 'pointer',
            placeholder: "ui-state-highlight",
            forcePlaceholderSize: true,
            cancel: ".portlet-toggle",
            start: function (event, ui) {
                ui.item.addClass('tilt');
                tilt_direction(ui.item);
            },
            stop: function (event, ui) {
                ui.item.removeClass("tilt");
                jQuery("html").unbind('mousemove', ui.item.data("move_handler"));
                ui.item.removeData("move_handler");
            },
            update: function (event, ui) {


                var statusPostData = {
                    action: "statusUpdate",
                    payload: {}
                };

                for (var i = 0; i < statusList.length; i++) {
                    if (jQuery(".contentInner.status_" + statusList[i]).length) {
                        statusPostData.payload[statusList[i]] = jQuery(".contentInner.status_" + statusList[i]).sortable('serialize');
                    }
                }

                leantime.rpc('Ideas.Ideas.bulkUpdateStatus', { payload: statusPostData.payload })
                    .catch(function (e) { console.error('Could not update idea statuses', e); });

            }
        });

        function tilt_direction(item)
        {
            var left_pos = item.position().left,
                move_handler = function (e) {
                    if (e.pageX >= left_pos) {
                        item.addClass("right");
                        item.removeClass("left");
                    } else {
                        item.addClass("left");
                        item.removeClass("right");
                    }
                    left_pos = e.pageX;
                };
            jQuery("html").bind("mousemove", move_handler);
            item.data("move_handler", move_handler);
        }

        jQuery(".portlet")
            .addClass("ui-widget ui-widget-content ui-helper-clearfix ui-corner-all")
            .find(".portlet-header")
            .addClass("ui-widget-header ui-corner-all")
            .prepend("<span class='ui-icon ui-icon-minusthick portlet-toggle'></span>");

        jQuery(".portlet-toggle").click(function () {
            var icon = jQuery(this);
            icon.toggleClass("ui-icon-minusthick ui-icon-plusthick");
            icon.closest(".portlet").find(".portlet-content").toggle();
        });

    };

    // The dialog says that it just created a board. The page behind it may have another board in its
    // address, and closing the dialog loads the page from there again: point it to the new board.
    document.addEventListener('lt:ui:content.loaded', function (event) {
        var created = event.detail.root.querySelector('[data-lt-new-idea-board]');
        var page = window.location.pathname.match(/^.*\/ideas\/(?:showBoards|advancedBoards)(?=\/|$)/);
        if (created && page) {
            window.history.replaceState(null, document.title, page[0] + '/' + created.getAttribute('data-lt-new-idea-board') + window.location.hash);
        }
    });

    // Make public what you want to have public, everything else is private
    return {
        setCloseModal:setCloseModal,
        toggleMilestoneSelectors: toggleMilestoneSelectors,
        openModalManually:openModalManually,
        initMasonryWall:initMasonryWall,
        initBoardControlModal:initBoardControlModal,
        initWallImageModals:initWallImageModals,
        initUserDropdown:initUserDropdown,
        initStatusDropdown:initStatusDropdown,
        setKanbanHeights:setKanbanHeights,
        initIdeaKanban:initIdeaKanban
    };
})();
