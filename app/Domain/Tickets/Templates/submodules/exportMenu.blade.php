{{-- The to-do table's Export menu: the list as shown (made in the browser, ticketsController.js), and
     the files the server makes (Controllers/Export.php). A program board has no to-dos of its own, so
     it only offers those of all projects. --}}
@php
    $exportProjectId = isset($availableProjects) ? null : (int) session('currentProject');
@endphp
<x-global::actions.dropdown variant="filter" menu-class="pull-right" keyboard>
    <x-slot:trigger class="btn-link">{!! __('datatables.buttons.download') !!}</x-slot:trigger>
    <li><a href="javascript:void(0);" data-lt-export-list>{{ __('links.export_list_as_shown') }}</a></li>
    @foreach (['todos' => 'tickets.view', 'comments' => 'comments.view'] as $content => $permission)
        @if ($exportProjectId !== null && can($permission, $exportProjectId))
            <li><a href="{{ BASE_URL }}/tickets/export?content={{ $content }}&amp;projectId={{ $exportProjectId }}">{{ __('links.export_project_'.$content) }}</a></li>
        @endif
        <li><a href="{{ BASE_URL }}/tickets/export?content={{ $content }}">{{ __('links.export_all_'.$content) }}</a></li>
    @endforeach
</x-global::actions.dropdown>
