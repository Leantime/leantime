@extends($layout)

@section('content')

@php
    $maxSize = \Leantime\Core\Files\FileManager::getMaximumFileUploadSize();
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>
        @include('connector::submodules.importProgress', ['currentStep' => 'connect'])

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h4">{{ __('headlines.import_upload') }}</x-global::elements.section-header>
        <p class="lt-lead">{{ __('text.import_upload_intro') }}</p>

        {{-- The whole box takes a dropped file; the button opens the file picker. --}}
        <form id="upload-form">
            <div class="fileUploadDrop fileUploadDrop--large" id="fileManager">
                <i class="fa fa-file-arrow-up fileUploadDrop-icon" aria-hidden="true"></i>
                <p class="fileUploadDrop-title">{{ __('text.import_drop_file') }}</p>
                <p class="fileUploadDrop-or">{{ __('text.import_drop_or') }}</p>
                <div class="file-upload-input"></div>
                <p class="fileUploadDrop-hint">{{ __('text.import_file_types') }}</p>
            </div>
            <div class="input-progress"></div>
            <div class="input-error" role="alert"></div>
        </form>

        {{-- How to export from each tool Leantime recognises: a tool shows once its import is installed and its steps are written. --}}
        @php
            $guides = array_filter($tools ?? [], fn (array $tool) => __('text.import_from_'.$tool['preset']) !== 'text.import_from_'.$tool['preset']);
        @endphp
        @if ($guides !== [])
            <div class="lt-import-help">
                <x-global::elements.section-header as="h5" :description="__('text.import_from_tool')">{{ __('headlines.import_from_tool') }}</x-global::elements.section-header>
                @foreach ($guides as $slug => $tool)
                    <x-global::elements.accordion size="sm" :title="$tool['name']" :open="$slug === ($fromTool ?? '')">
                        <p>{{ __('text.import_from_'.$tool['preset']) }}</p>
                        <p><a href="{{ \Leantime\Domain\CsvImport\Services\CsvImport::DOCS_URL }}#from-{{ $slug }}" target="_blank" rel="noopener">{{ sprintf(__('links.import_from_guide'), $tool['name']) }}</a></p>
                    </x-global::elements.accordion>
                @endforeach
            </div>
        @else
            <p class="lt-cell-note lt-import-help">{{ __('text.import_export_help') }} <a href="{{ \Leantime\Domain\CsvImport\Services\CsvImport::DOCS_URL }}" target="_blank" rel="noopener">{{ __('links.import_export_help') }}</a></p>
        @endif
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
                allowedFileTypes: ['.csv', '.tsv', '.txt', '.xlsx', '.xls']
            }
        });

        uppy.use(Uppy.DropTarget, { target: '#fileManager' });
        uppy.use(Uppy.FileInput, {
            target: '.file-upload-input',
            pretty: true,
            locale: { strings: { chooseFiles: {!! json_encode(' '.__('buttons.import_choose_file')) !!} } }
        });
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
