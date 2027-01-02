/**
 * "From another Leantime": sends the file as soon as it is chosen, says that it takes a while, and
 * sends each step only once. A second click would start a second import and lose the answer of the first.
 */
leantime.fullImport = (function () {
    var sent = false;

    function send(form) {
        var wait = form.querySelector('[data-full-import-wait]');
        sent = true;
        wait.textContent = wait.dataset.fullImportWait;
    }

    function fileStep(form) {
        var input = form.querySelector('input[type="file"]');
        var drop = form.querySelector('.fileUploadDrop');

        function sendFile() {
            if (sent || input.files.length === 0) {
                return;
            }
            send(form);
            form.submit();
        }

        form.querySelector('[data-full-import-choose]').addEventListener('click', function () {
            input.click();
        });
        input.addEventListener('change', sendFile);
        drop.addEventListener('dragover', function (event) {
            event.preventDefault();
        });
        drop.addEventListener('drop', function (event) {
            event.preventDefault();
            input.files = event.dataTransfer.files;
            sendFile();
        });
    }

    function checkStep(form) {
        form.addEventListener('submit', function (event) {
            if (sent) {
                event.preventDefault();
                return;
            }
            // Cancel is a button of this form too, and doesn't take long.
            if (event.submitter && event.submitter.value === 'import') {
                send(form);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-full-import="file"]').forEach(fileStep);
        document.querySelectorAll('[data-full-import="check"]').forEach(checkStep);
    });

    // The browser's Back button can bring the page back as it was left.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            sent = false;
            document.querySelectorAll('[data-full-import-wait]').forEach(function (wait) {
                wait.textContent = '';
            });
        }
    });

    return {};
})();
