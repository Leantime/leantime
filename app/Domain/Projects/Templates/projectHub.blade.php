@extends($layout)

@section('content')

    @props([
        'includeTitle' => true,
        'allProjects' => []
    ])

    {{-- The hub's big greeting below is its visible title; this header names the page for screen
         readers and the browser tab. --}}
    <x-global::layout.page-header visuallyHidden>{{ __('label.project_hub') }}</x-global::layout.page-header>

    <div class="maincontent" style="margin-top:0px">
        {{-- Clients of the person's own projects, without the entry for projects that have none. --}}
        @php $filterClients = array_filter($clients, fn (array $client): bool => ! empty($client['id'])); @endphp
        <x-tickets::portfolio-tabs>
            @if ($filterClients !== [])
                <x-slot:actions>
                    <x-global::actions.dropdown variant="filter">
                        <x-slot:trigger class="btn-link">{!! __('label.roles.client') !!}: <span class="viewText">{{ $filterClients[$currentClient]['name'] ?? __('headline.all_clients') }}</span><span class="caret"></span></x-slot:trigger>
                        <li><a href="{{ BASE_URL }}/projects/showMy" @class(['active' => empty($currentClient)])>{{ __('headline.all_clients') }}</a></li>
                        @foreach ($filterClients as $client)
                            <li><a href="{{ BASE_URL }}/projects/showMy?client={{ $client['id'] }}" @class(['active' => (int) $currentClient === (int) $client['id']])>{{ $client['name'] }}</a></li>
                        @endforeach
                    </x-global::actions.dropdown>
                </x-slot:actions>
            @endif
        </x-tickets::portfolio-tabs>

        <div style="padding:10px 0px">
            <div class="center">
                <span style="font-size:38px; color:var(--main-titles-color););">
                    {{ __("headline.project_hub") }}
                </span><br />
                <span style="font-size:18px; color:var(--main-titles-color););">
                   {{ __("text.project_hub_intro") }}
                    @can('projects.create')
                        <br /><br /><x-global::forms.button tag="a" link="#/projects/createnew" contentRole="default">{!! __("menu.create_something_new") !!}</x-global::forms.button>
                    @endcan
                </span>
                <br />
                <br />
            </div>
        </div>

        @if(is_array($allProjects) && count($allProjects) == 0)
            <x-global::undrawSvg image="undraw_a_moment_to_relax_bbpa.svg" style="color:var(--main-titles-color);" maxWidth="30%">
            </x-global::undrawSvg>

        @endif

        @include('projects::partials.projectHubProjects')
    </div>
@endsection

