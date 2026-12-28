{{-- "Export everything": one ZIP with all data and files. Sent to Controllers/FullExport.php. --}}
<x-global::layout.content-box>
    <x-global::elements.section-header as="h5">{{ __('headlines.export_everything') }}</x-global::elements.section-header>
    <p>{{ __('text.export_everything') }}</p>
    <p>{{ __('text.export_everything_private') }}</p>
    <p>{{ __('text.export_everything_left_out') }}</p>

    <form method="post" action="{{ BASE_URL }}/connector/fullExport">
        @if (! session('userdata.isExternalAuth'))
            <x-global::forms.field for="exportPassword" :label="__('label.export_password')">
                <x-global::forms.text-input type="password" name="password" id="exportPassword" autocomplete="current-password" required />
            </x-global::forms.field>
        @endif
        <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.export_everything') }}</x-global::forms.button>
    </form>
</x-global::layout.content-box>
