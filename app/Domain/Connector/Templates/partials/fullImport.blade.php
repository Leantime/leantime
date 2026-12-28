{{-- "Import everything": takes the ZIP of "Export everything". Sent to Controllers/FullImport.php. --}}
<x-global::layout.content-box>
    <x-global::elements.section-header as="h5">{{ __('headlines.import_everything') }}</x-global::elements.section-header>
    <p>{{ __('text.import_everything') }}</p>

    @if ($importWhyNot !== null)
        <p>{{ __($importWhyNot) }}</p>
    @else
        <form method="post" action="{{ BASE_URL }}/connector/fullImport" enctype="multipart/form-data">
            <x-global::forms.field for="fullImportFile" :label="__('label.import_everything_file')" :help="sprintf(__('text.import_everything_limit'), $importLimit)">
                <x-global::forms.text-input type="file" name="file" id="fullImportFile" accept=".zip" aria-describedby="fullImportFile-help" required />
            </x-global::forms.field>
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_everything_check') }}</x-global::forms.button>
        </form>
    @endif
</x-global::layout.content-box>
