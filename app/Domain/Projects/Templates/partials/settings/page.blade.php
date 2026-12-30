{{--
    Project settings, one panel per section: a menu beside the open section, each section one panel with one Save.
    Shown instead of the tabs in showProject.blade.php while "New settings layout" is on. Same forms, field names
    and tab ids (#team, #todosettings …) as there, and the same plugin hooks.
--}}
@php
    $isClosed = (int) ($project['state'] ?? 0) === -1;
@endphp

<x-global::layout.page-header icon="fa fa-cog" :eyebrow="__('label.administration')">
    {{ __('menu.project_settings_tooltip') }}
    <x-slot:actions>
        <x-global::actions.dropdown variant="header-menu" keyboard>
            <li><a href="{{ BASE_URL }}/projects/duplicateProject/{{ $project['id'] }}" class="duplicateProjectModal"><i class="fa fa-clone" aria-hidden="true"></i> {{ __('link.duplicate_project') }}</a></li>
            <li><a href="{{ BASE_URL }}/projects/delProject/{{ $project['id'] }}" class="delete"><i class="fa fa-trash-can" aria-hidden="true"></i> {{ __('label.deleteProject') }}</a></li>
        </x-global::actions.dropdown>
    </x-slot:actions>
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box class="lt-settings-page">

        {!! $tpl->displayNotification() !!}

        <x-global::navigation.section-tabs class="projectTabs" layout="menu" :label="__('menu.project_settings_tooltip')" remember="hash">
            <x-slot:tabs>
                <x-global::navigation.section-tabs.tab for="projectdetails" icon="fa-leaf">{!! __('tabs.projectdetails') !!}</x-global::navigation.section-tabs.tab>
                <x-global::navigation.section-tabs.tab for="team" icon="fa-group">{!! __('tabs.team') !!}</x-global::navigation.section-tabs.tab>
                <x-global::navigation.section-tabs.tab for="todosettings" icon="fa-list-ul">{!! __('tabs.todosettings') !!}</x-global::navigation.section-tabs.tab>
                <x-global::navigation.section-tabs.tab for="modules" icon="fa-puzzle-piece">{{ __('tabs.modules') }}</x-global::navigation.section-tabs.tab>
                <x-global::navigation.section-tabs.tab for="integrations" icon="fa-plug">{!! __('tabs.Integrations') !!}</x-global::navigation.section-tabs.tab>
                @dispatchEvent('projectTabsList')
            </x-slot:tabs>

            <div id="projectdetails">@include('projects::partials.settings.details')</div>
            <div id="team">@include('projects::partials.settings.team')</div>
            <div id="todosettings">@include('projects::partials.settings.statuses')</div>
            <div id="modules">
                <x-global::hx endpoint="modulemanager/projectModules/get/{{ $project['id'] }}" trigger="load" loaderCount="4" />
            </div>
            <div id="integrations">@include('projects::partials.settings.integrations')</div>
            @dispatchEvent('projectTabsContent')
        </x-global::navigation.section-tabs>
    </x-global::layout.content-box>
</div>

{{-- projectsController.addToDoStatus copies this for each new status. --}}
<template class="newStatusTpl">
    @include('projects::partials.settings.statusRow', ['key' => 'XXNEWKEYXX', 'status' => ['name' => '', 'class' => 'label-blue', 'statusType' => 'NEW', 'kanbanCol' => false, 'sortKey' => '']])
</template>
