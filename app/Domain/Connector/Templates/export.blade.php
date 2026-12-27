@extends($layout)

@section('content')

<x-global::layout.page-header icon="fa-solid fa-file-export">
    {{ __('headlines.export_data') }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>

        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h5">{{ __('headlines.export_choose') }}</x-global::elements.section-header>
        <p>{{ __('text.export_intro') }}</p>

        <form method="post" action="{{ BASE_URL }}/connector/export">
            <div class="tw-mb-m" role="group" aria-label="{{ __('headlines.export_choose') }}">
                @foreach (\Leantime\Domain\Connector\Services\DataExport::CONTENTS as $content => $fileName)
                    <p>
                        <x-global::forms.checkbox name="contents[]" :value="$content" :checked="in_array($content, $ticked, true)" :description="__('text.export_'.$content)">{{ __('label.export_'.$content) }}</x-global::forms.checkbox>
                    </p>
                @endforeach
            </div>
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('links.export') }}</x-global::forms.button>
        </form>

    </x-global::layout.content-box>
</div>

@endsection
