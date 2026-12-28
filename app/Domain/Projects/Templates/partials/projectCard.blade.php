@props([
    'project' => [],
    'type' => 'simple'
])

<x-global::elements.card compact class="projectBox" id="projectBox-{{ $project['id'] }}">
    <div class="row" >
        <div class="col-md-12 fixed">
            <div class="row tw-pb-sm">
                <div class="col-md-10">
                    <a href="{{ BASE_URL }}/dashboard/show?projectId={{ $project['id'] }}">
                        <span class="projectAvatar">
                            @if(isset($projectTypeAvatars[$project["type"]]) && $projectTypeAvatars[$project["type"]] != "avatar")
                                <span class="{{ $projectTypeAvatars[$project["type"]] }}"></span>
                            @else
                                <img src='{{ BASE_URL }}/api/projects?projectAvatar={{ $project["id"] }}&v={{  format($project['modified'])->timestamp() }}' />
                            @endif
                        </span>
                        @if($project["clientName"] != '')
                            <small>{{ $project["clientName"] }}</small><br />
                        @else
                            <small>{{ __('projectType.'.$project["type"] ?? 'project') }}</small><br />
                        @endif
                        <strong>{{ $project['name'] }} <i class="fa-solid fa-up-right-from-square"></i></strong>
                    </a>
                </div>
                <div class="col-md-2 tw-text-right">
                    <a  href="javascript:void(0);"
                        hx-patch="{{ BASE_URL }}/hx/projects/projectCard/toggleFavorite"
                        hx-vals='{"isFavorite": {{ (int) $project['isFavorite'] }}, "projectId": {{ $project['id'] }}, "type": "{{ $type === 'simple' ? 'simple' : 'detailed' }}"}'
                        hx-target="#projectBox-{{ $project['id'] }}"
                        onclick="jQuery(this).addClass('go')"
                        hx-swap="none"
                        {{-- Renders nothing itself: the surrounding project list re-sorts on the favorite event. --}}
                        data-lt-refresh-container
                        class="favoriteClick favoriteStar pull-right margin-right {{ $project['isFavorite'] ? 'isFavorite' : ''}} tw-mr-[5px]"
                        data-tippy-content="{{ __('label.favorite_tooltip') }}"
                        aria-label="{{ __('label.favorite_tooltip') }}">
                            <i class="{{ $project['isFavorite'] ? 'fa-solid' : 'fa-regular' }} fa-star"></i>
                    </a>
                </div>
            </div>

            @if($type != "simple")
                <div id="projectProgressBox-{{ $project['id'] }}"
                    hx-get="{{ BASE_URL }}/hx/projects/projectCardProgress/getProgress?pId={{ $project['id'] }}"
                    hx-trigger="intersect once" data-lt-load-near
                    hx-swap="innerHTML"
                    hx-target="#projectProgressBox-{{ $project['id'] }}"
                    hx-indicator="find .htmx-indicator">
                    {{-- As high as the progress of a team that fits on one row, so the cards don't grow when it
                         arrives. The loading shape is taller on narrow screens and is cut off here. --}}
                    <div style="height: 97px; overflow: hidden;">
                        <div class="htmx-indicator">
                            <x-global::loadingText type="card" count="1" />
                        </div>
                    </div>
                </div>
            @endif

        </div>
    </div>
</x-global::elements.card>
