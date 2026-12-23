// Sign-up screens (Auth/Templates/userInvite.blade.php and userInviteSetup.blade.php): the page and
// the small My Work follow each choice while it is picked. Saving happens with the form.
leantime.signupSetup = (function () {

    // Which setting a screen changes: the form's data-setup-choice.
    var previews = {
        mode: function (value, preview) {
            leantime.snippets.toggleTheme(value);
            preview.dataset.mode = value;
        },
        look: function (value, preview) {
            leantime.snippets.toggleBg(value);
            preview.dataset.look = value;
        },
        text: function (value) {
            leantime.snippets.toggleFont(value);
        },
        background: function (value, preview, choice) {
            leantime.snippets.toggleColors(choice.dataset.accent1, choice.dataset.accent2);
        }
    };

    var showChoice = function (choice) {
        var form = choice.closest('form[data-setup-choice]');
        var preview = document.querySelector('.lt-setup-preview');
        var radio = choice.querySelector('input');
        var show = form ? previews[form.dataset.setupChoice] : null;

        if (show && preview && radio) {
            show(radio.value, preview, choice);
        }
    };

    // First visit: start on the computer's own light or dark setting. Shown even when that choice is
    // already picked: a cookie from an earlier sign-in can have drawn the page in the other one.
    var matchComputer = function (form) {
        var wantsDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
        var radio = form.querySelector('input[value="' + (wantsDark ? 'dark' : 'light') + '"]');
        var choice = radio ? radio.closest('.selectable') : null;
        if (choice) {
            choice.click();
        }
    };

    // The preview's "Hi <name>" follows what is typed.
    var showName = function (input) {
        var target = document.querySelector('[data-setup-name]');
        if (target) {
            target.textContent = input.value.split(' ')[0];
        }
    };

    jQuery(function () {
        jQuery('form[data-setup-choice]').on('click', '.selectable', function () {
            showChoice(this);
        });
        jQuery('[data-setup-name-input]').on('input', function () {
            showName(this);
        });

        // Show the answer that is already picked: this browser may not have the saved look yet, e.g.
        // when an invite is continued on another computer.
        var pickedRadio = document.querySelector('form[data-setup-choice] .selectable input:checked');
        if (pickedRadio) {
            showChoice(pickedRadio.closest('.selectable'));
        }

        var firstVisit = document.querySelector('form[data-setup-match-computer]');
        if (firstVisit) {
            // After the selectable component has set up its click handlers.
            setTimeout(function () {
                matchComputer(firstVisit);
            }, 0);
        }
    });

    return {
        showChoice: showChoice
    };

})();
