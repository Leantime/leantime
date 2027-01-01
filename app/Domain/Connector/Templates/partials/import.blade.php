{{-- The Import tab: one card for each way to bring data in. --}}
<x-connector::way :title="__('headlines.import_from_other')" image="undraw_spreadsheets_re_alt0.svg">
    <p>{{ __('text.import_from_other') }}</p>
    <ul class="lt-way-tools">
        @foreach ($tools as $slug => $tool)
            <li><x-global::elements.badge href="{{ BASE_URL }}/csvImport/upload?from={{ $slug }}">{{ $tool['name'] }}</x-global::elements.badge></li>
        @endforeach
        <li><x-global::elements.badge href="{{ BASE_URL }}/csvImport/upload">{{ __('label.import_any_file') }}</x-global::elements.badge></li>
    </ul>
    <x-slot:action>
        <x-global::forms.button tag="a" link="{{ BASE_URL }}/csvImport/upload" contentRole="primary">{{ __('buttons.import_from_other') }}</x-global::forms.button>
    </x-slot:action>
</x-connector::way>

{{-- What plugins add. --}}
@foreach ($providers as $provider)
    <x-connector::way :title="$provider->name">
        <x-slot:picture>
            <span class="lt-way-logo"><img src="{{ BASE_URL }}/{{ ltrim($provider->image, '/') }}" alt="" /></span>
        </x-slot:picture>
        <p>{!! $provider->description !!}</p>
        <x-slot:action>
            @if (! empty($provider->button['url']))
                <x-global::forms.button tag="a" link="{{ $provider->button['url'] }}" contentRole="primary">{{ $provider->button['text'] }}</x-global::forms.button>
            @else
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/integration?provider={{ $provider->id }}" contentRole="primary">{{ __('buttons.create_new_integration') }}</x-global::forms.button>
            @endif
        </x-slot:action>
    </x-connector::way>
@endforeach
