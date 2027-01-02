@extends($layout)

@section('content')

@php
    $maxSize = \Leantime\Core\Files\FileManager::getMaximumFileUploadSize();
    // The tool picked on the Import & export page, or null for any other file.
    $picked = $tools[$fromTool ?? ''] ?? null;
@endphp

<x-global::layout.page-header icon="fa-solid fa-right-left">
    {{ __('headlines.integrations') }} / {{ $picked ? sprintf(__('headlines.import_upload_from'), $picked['name']) : $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box :resizable="false" :rightWidth="340">
        @include('connector::submodules.importProgress', ['currentStep' => 'connect'])

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h2" :description="__('text.import_upload_checked')">{{ $picked ? sprintf(__('headlines.import_upload_add_from'), $picked['name']) : __('headlines.import_upload_add') }}</x-global::elements.section-header>

        {{-- The whole box takes a dropped file; the button opens the file picker. --}}
        <form id="upload-form">
            <div class="fileUploadDrop fileUploadDrop--large" id="fileManager">
                <i class="fa fa-file-arrow-up fileUploadDrop-icon" aria-hidden="true"></i>
                <p class="fileUploadDrop-title">{{ __('text.import_drop_file') }}</p>
                <p class="fileUploadDrop-or">{{ __('text.import_drop_or') }}</p>
                <div class="file-upload-input"></div>
                <p class="fileUploadDrop-hint">{{ __($picked && $fromTool !== 'trello' ? 'text.import_file_types_table' : 'text.import_file_types') }}</p>
            </div>
            <div class="input-progress"></div>
            <div class="input-error" role="alert"></div>
        </form>

        <div class="lt-form-actions lt-form-actions--start">
            <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/show" contentRole="tertiary">{{ __('buttons.cancel') }}</x-global::forms.button>
        </div>

        {{-- How to export from the picked tool. Without one: from each tool Leantime recognises, then from any other. --}}
        <x-slot:right>
            @if ($picked)
            <x-global::elements.section-header as="h3">{{ sprintf(__('headlines.import_where_file_from'), $picked['name']) }}</x-global::elements.section-header>
            @include('csvimport::partials.toolSteps', ['tool' => $picked, 'slug' => $fromTool])
            <p class="lt-import-hint"><a href="{{ BASE_URL }}/csvImport/upload">{{ __('links.import_other_tools') }}</a></p>
            @else
            <x-global::elements.section-header as="h3" :description="__('text.import_pick_tool')">{{ __('headlines.import_where_file') }}</x-global::elements.section-header>
            <div class="lt-import-tools">
                @foreach ($tools ?? [] as $slug => $tool)
                    <x-global::elements.accordion size="sm" :title="$tool['name']">
                        @include('csvimport::partials.toolSteps')
                    </x-global::elements.accordion>
                @endforeach
                <x-global::elements.accordion size="sm" :title="__('label.import_other_tool')">
                    <p>{{ __('text.import_other_tool') }}</p>
                    <p><a href="{{ \Leantime\Domain\CsvImport\Services\CsvImport::DOCS_URL }}#export-from-your-old-tool" target="_blank" rel="noopener">{{ __('links.import_export_help') }}</a></p>
                </x-global::elements.accordion>
            </div>
            @endif
        </x-slot:right>
    </x-global::layout.content-box>
</div>

@once
<script>
    (function () {
        // Uppy comes with the global scripts; without it the drop area stays a plain page.
        if (typeof window.Uppy === 'undefined' || typeof window.Uppy.Uppy !== 'function') {
            return;
        }
        const uppy = new Uppy.Uppy({
            debug: false,
            autoProceed: true,
            restrictions: {
                maxFileSize: {{ $maxSize }},
                // The reader goes by the file's content; this only keeps the picker to files it can
                // read. An older Excel file (.xls) is let through, so the upload can say how to save it.
                allowedFileTypes: ['.csv', '.tsv', '.txt', '.xlsx', '.xls', '.json']
            }
        });

        uppy.use(Uppy.DropTarget, { target: '#fileManager' });
        uppy.use(Uppy.FileInput, {
            target: '.file-upload-input',
            pretty: true,
            locale: { strings: { chooseFiles: {!! json_encode(' '.__('buttons.import_choose_file')) !!} } }
        });
        // Uppy draws its own button; this gives it the look of ours.
        document.querySelector('.file-upload-input button')?.classList.add('btn', 'btn-primary');
        uppy.use(Uppy.XHRUpload, {
            endpoint: '{{ BASE_URL }}/csvImport/upload',
            formData: true,
            fieldName: 'file'
        });
        uppy.use(Uppy.StatusBar, { target: '.input-progress', hideUploadButton: false, hideAfterFinish: false });
        uppy.use(Uppy.Form, { target: '#upload-form' });

        uppy.on('restriction-failed', (file, error) => {
            jQuery('.input-error').html(jQuery("<span class='label-important'></span>").text(error.message));
        });

        // Next: what was found in the file, before anything is matched.
        uppy.on('upload-success', (file, response) => {
            jQuery('.input-error').text('');
            window.location.href = '{{ BASE_URL }}/csvImport/preview?integrationId=' + response.body.id;
        });

        uppy.on('upload-error', (file, error, response) => {
            const message = response && response.body && response.body.error ? response.body.error : error.message;
            jQuery('.input-error').html(jQuery("<span class='label-important'></span>").text(message));
            uppy.cancelAll();
        });
    })();
</script>
@endonce

@endsection
