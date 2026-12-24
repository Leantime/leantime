@extends($layout)
@section('content')

<x-global::layout.page-header icon="fa {{ $tpl->getModulePicture() }}" :eyebrow="__('label.administration')">
    {!! sprintf(__('headline.delete_client'), e($client['name'])) !!}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>

        {!! $tpl->displayNotification() !!}

        <x-global::elements.card>

            <x-slot:title>{!! __('subtitles.delete') !!}</x-slot:title>

            @if (! empty($blockingProjects))
                <p>{{ __('text.client_projects_have_todos') }}</p>
                <ul>
                    @foreach ($blockingProjects as $project)
                        <li><a href="{{ BASE_URL }}/projects/showProject/{{ $project['id'] }}">{{ $project['name'] }}</a></li>
                    @endforeach
                </ul>
                <x-global::forms.button tag="a" link="/clients/showClient/{{ $client['id'] }}" contentRole="tertiary">{!! __('buttons.back') !!}</x-global::forms.button>
            @else
            <form method="post">

                @dispatchEvent('afterFormOpen')

                <p>{!! __('text.confirm_client_deletion') !!}<br /></p>
                @if (! empty($clientProjects))
                    <p>{{ sprintf(__('text.client_deletion_deletes_projects'), count($clientProjects)) }}</p>
                    <ul>
                        @foreach ($clientProjects as $project)
                            <li>{{ $project['name'] }}</li>
                        @endforeach
                    </ul>
                @endif
                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.yes_delete')" name="del" />
                <x-global::forms.button tag="a" link="/clients/showClient/{{ $client['id'] }}" contentRole="tertiary">{!! __('buttons.back') !!}</x-global::forms.button>

                @dispatchEvent('beforeFormClose')

            </form>
            @endif
        </x-global::elements.card>

    </x-global::layout.content-box>
</div>

@endsection
