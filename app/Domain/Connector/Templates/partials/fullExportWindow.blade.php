{{-- The window of "Export everything": the password, and what the file has. Sent to Controllers/FullExport.php. --}}
<div class="lt-export-window">
    <x-global::actions.modal-header icon="fa-solid fa-box-archive" :title="__('buttons.export_everything')" />
    <p>{{ __('text.export_everything') }}</p>

    <form method="post" action="{{ BASE_URL }}/connector/fullExport">
        @if ($exportAsksForPassword)
            <x-global::forms.field for="exportPassword" :label="__('label.export_password')" :help="__('text.export_password')">
                <x-global::forms.text-input type="password" name="password" id="exportPassword" autocomplete="current-password" aria-describedby="exportPassword-help" required />
            </x-global::forms.field>
        @endif
        <x-global::elements.accordion size="sm" :title="__('label.export_whats_in')">
            <p>{{ __('text.export_everything_private') }}</p>
            <p>{{ __('text.export_everything_left_out') }}</p>
        </x-global::elements.accordion>
        <div class="lt-form-actions">
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.export_download') }}</x-global::forms.button>
        </div>
    </form>
</div>
