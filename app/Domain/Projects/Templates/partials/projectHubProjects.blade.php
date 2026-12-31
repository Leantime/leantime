{{-- The cards of My Projects. They load again when a favorite changes, for the client that is picked. --}}
<div id="myProjectsHub"
     hx-get="{{ BASE_URL }}/projects/projectHubProjects/get{{ empty($currentClient) ? '' : '?client='.(int) $currentClient }}"
     hx-trigger="{{ \Leantime\Domain\Projects\Events\ProjectFavoriteAdded::CLIENT_EVENT }} from:body, {{ \Leantime\Domain\Projects\Events\ProjectFavoriteRemoved::CLIENT_EVENT }} from:body"
     hx-target="#myProjectsHub"
     hx-swap="outerHTML">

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
