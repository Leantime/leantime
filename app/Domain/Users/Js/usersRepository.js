leantime.usersRepository = (function () {

    //Functions

    var saveUserPhoto = function (photo) {
        var formData = new FormData();
        formData.append('file', photo);
        jQuery.ajax(
            {
                type: 'POST',
                url: leantime.appUrl + '/users/profileImage',
                data: formData,
                processData: false,
                contentType: false,
                success: function (resp) {

                    jQuery('#save-picture').removeClass('running');

                    location.reload();
                },
                error:  function (err) {
                    console.log(err);
                }
            }
        );
    };

    var updateUserViewSettings = function (module, value) {

        // Not leantime.rpc: API requests don't change the session, and the page reads the choice from there.
        window.htmx.ajax('POST', leantime.appUrl + '/hx/users/viewSettings/save', {
            target: 'body',
            swap: 'none',
            values: { view: module, value: value }
        });

    };

    // Make public what you want to have public, everything else is private
    return {
        saveUserPhoto: saveUserPhoto,
        updateUserViewSettings:updateUserViewSettings
    };
})();
