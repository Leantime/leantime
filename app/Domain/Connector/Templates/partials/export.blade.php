{{-- The Export tab: one card for each way to take data out. The to-dos are sent to Controllers/Export.php. --}}
<x-connector::way :title="__('headlines.export_todos')" image="undraw_spreadsheets_re_alt0.svg" :best="__('text.export_todos_best')">
    <p>{{ __('text.export_todos') }}</p>
    <x-slot:action>
        <form method="post" action="{{ BASE_URL }}/connector/export">
            <p><x-global::forms.checkbox name="comments" value="1">{{ __('label.export_with_comments') }}</x-global::forms.checkbox></p>
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.export_todos') }}</x-global::forms.button>
        </form>
    </x-slot:action>
</x-connector::way>

@if (\Leantime\Domain\Connector\Services\FullExport::isForAdmins())
<x-connector::way :title="__('headlines.export_everything')" image="undraw_image__folder_re_hgp7.svg" :best="__('text.export_everything_best')">
    <p>{{ __('text.export_everything_short') }}</p>
    <x-slot:action>
        <x-global::forms.button tag="a" link="#/connector/fullExport" contentRole="primary">{{ __('buttons.export_everything') }}</x-global::forms.button>
    </x-slot:action>
</x-connector::way>
@endif
