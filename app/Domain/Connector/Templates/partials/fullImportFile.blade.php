{{-- Step 1 of the full import: the ZIP from the other Leantime. It is sent as soon as it is chosen. --}}
<x-global::elements.section-header as="h2">{{ __('headlines.import_everything_choose') }}</x-global::elements.section-header>
<form method="post" action="{{ BASE_URL }}/connector/fullImport" enctype="multipart/form-data" data-full-import="file">
    <div class="fileUploadDrop fileUploadDrop--large">
        <i class="fa fa-file-arrow-up fileUploadDrop-icon" aria-hidden="true"></i>
        <p class="fileUploadDrop-title">{{ __('text.import_drop_file') }}</p>
        <p class="fileUploadDrop-or">{{ __('text.import_drop_or') }}</p>
        <input type="file" name="file" id="fullImportFile" accept=".zip" class="sr-only" tabindex="-1" aria-hidden="true" />
        <x-global::forms.button inputType="button" contentRole="primary" data-full-import-choose>{{ __('buttons.import_choose_file') }}</x-global::forms.button>
        <p class="fileUploadDrop-hint">{{ sprintf(__('text.import_everything_limit'), $importLimit) }}</p>
    </div>
    <p role="status" data-full-import-wait="{{ __('text.import_everything_wait_check') }}"></p>
</form>
<div class="lt-form-actions lt-form-actions--start">
    <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/show" contentRole="tertiary">{{ __('buttons.cancel') }}</x-global::forms.button>
</div>
