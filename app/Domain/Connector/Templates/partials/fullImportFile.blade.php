{{-- Step 1 of the full import: the ZIP from the other Leantime. It is sent as soon as it is chosen. --}}
<x-global::elements.section-header as="h2">{{ __('headlines.import_everything_choose') }}</x-global::elements.section-header>
<form method="post" action="{{ BASE_URL }}/connector/fullImport" enctype="multipart/form-data" id="fullImportForm">
    <div class="fileUploadDrop fileUploadDrop--large" id="fullImportDrop">
        <i class="fa fa-file-arrow-up fileUploadDrop-icon" aria-hidden="true"></i>
        <p class="fileUploadDrop-title">{{ __('text.import_drop_file') }}</p>
        <p class="fileUploadDrop-or">{{ __('text.import_drop_or') }}</p>
        <input type="file" name="file" id="fullImportFile" accept=".zip" class="sr-only" required />
        <label for="fullImportFile" class="btn btn-primary">{{ __('buttons.import_choose_file') }}</label>
        <p class="fileUploadDrop-hint">{{ sprintf(__('text.import_everything_limit'), $importLimit) }}</p>
    </div>
    <p id="fullImportWait" role="status" data-text="{{ __('text.import_everything_wait_check') }}"></p>
</form>
<div class="lt-form-actions lt-form-actions--start">
    <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/show" contentRole="tertiary">{{ __('buttons.cancel') }}</x-global::forms.button>
</div>

@once
<script>
    (function () {
        const input = document.getElementById('fullImportFile');
        const drop = document.getElementById('fullImportDrop');
        const wait = document.getElementById('fullImportWait');
        const send = () => {
            if (input.files.length === 0) {
                return;
            }
            wait.textContent = wait.dataset.text;
            input.form.submit();
        };
        input.addEventListener('change', send);
        drop.addEventListener('dragover', (event) => event.preventDefault());
        drop.addEventListener('drop', (event) => {
            event.preventDefault();
            input.files = event.dataTransfer.files;
            send();
        });
    })();
</script>
@endonce
