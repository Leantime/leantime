{{-- "Export your data": tick what to download. Sent to Controllers/Export.php. --}}
<x-global::layout.content-box>
    <x-global::elements.section-header as="h5">{{ __('headlines.export_data') }}</x-global::elements.section-header>
    <p>{{ __('text.export_intro') }}</p>

    <form method="post" action="{{ BASE_URL }}/connector/export">
        <div class="tw-mb-m" role="group" aria-label="{{ __('headlines.export_data') }}">
            @foreach (\Leantime\Domain\Connector\Services\DataExport::CONTENTS as $content => $fileName)
                <p>
                    <x-global::forms.checkbox name="contents[]" :value="$content" :checked="$content === 'todos'" :description="__('text.export_'.$content)">{{ __('label.export_'.$content) }}</x-global::forms.checkbox>
                </p>
            @endforeach
        </div>
        <x-global::forms.button inputType="submit" contentRole="primary">{{ __('links.export') }}</x-global::forms.button>
    </form>
</x-global::layout.content-box>
