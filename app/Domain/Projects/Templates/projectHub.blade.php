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
        <x-tickets::portfolio-tabs />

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

        <div id="myProjectsHub"
             hx-get="{{BASE_URL}}/projects/projectHubProjects/get"
             hx-trigger="{{ \Leantime\Domain\Projects\Events\ProjectFavoriteAdded::CLIENT_EVENT }} from:body, {{ \Leantime\Domain\Projects\Events\ProjectFavoriteRemoved::CLIENT_EVENT }} from:body"
             hx-target="#myProjectsHub"
             hx-swap="outerHTML">

            @if (count($clients) > 0)
                <x-global::actions.dropdown variant="subject" as="div" class="pull-right">
                    <x-slot:trigger class="btn btn-default">
                        @if ($currentClientName != '')
                            {{ $currentClientName }}
                        @else
                            {{ __("headline.all_clients") }}
                        @endif

                        <i class="fa fa-caret-down"></i>
                    </x-slot:trigger>
                    <li><a href="{{ CURRENT_URL }}">{{ __("headline.all_clients") }}</a></li>
                    @foreach ($clients as $key => $value)
                        <li>
                            <a  href="javascript:void(0);"
                                hx-get="{{BASE_URL}}/projects/projectHubProjects/get?client={{ $key }}"
                                hx-target="#myProjectsHub"
                                hx-swap="outerHTML">{{ $value['name'] }}</a>
                        </li>
                    @endforeach

                </x-global::actions.dropdown>
            @endif

            @if (count($allProjects) == 0)
                <br /><br />
                <div class='center'>
                    <div style='width:70%; color:var(--main-titles-color)' class='svgContainer'>
                        {{ __('notifications.not_assigned_to_any_project') }}
                        @can('projects.create')
                            <br /><br />
                            <x-global::forms.button tag="a" link="{{ BASE_URL }}/projects/newProject" contentRole="primary">{{ __('link.new_project') }}</x-global::forms.button>
                        @endcan
                    </div>
                </div>
            @endif

            <x-global::elements.accordion id="myProjectsHub-favorites" open onPage>
<x-slot:title>⭐ {{ __('headlines.my_favorites') }}</x-slot:title>
                    <div class="row">
                        @php
                            $hasFavorites = false;
                        @endphp
                        @foreach ($allProjects as $project)
                            @if($project['isFavorite'] == true)
                                <div class="col-md-4">
                                    @include("projects::partials.projectCard", ["project" => $project,  "type" => "detailed"])
                                </div>
                                @php
                                    $hasFavorites = true;
                                @endphp
                            @endif
                        @endforeach
                        @if($hasFavorites === false)
                            <div style="color:var(--main-titles-color)">
                                {{ __("text.no_favorites") }}
                            </div>
                        @endif
                    </div>
                </x-global::elements.accordion>


            <x-global::elements.accordion id="myProjectsHub-otherProjects" open onPage>
<x-slot:title>{{ __("text.all_assigned_projects")  }}</x-slot:title>

                    <div class="row">
                        @foreach ($allProjects as $project)
                            @if($project['isFavorite'] == false)

                                <div class="col-md-3">
                                    @include("projects::partials.projectCard", ["project" => $project, "type" => "detailed"])
                                </div>

                            @endif
                        @endforeach
                    </div>
                </x-global::elements.accordion>
        </div>
    </div>
@endsection

