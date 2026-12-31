{{-- The page header of both plugin pages (Store and Manage). --}}
<x-global::layout.page-header icon="fa fa-puzzle-piece">
    {{ __('headlines.plugins') }}
    <x-slot:actions>
        <x-global::actions.dropdown variant="header-menu" keyboard>
            @if (! $pluginsReadOnly)
                <li><a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="checkUpdates" data-post-value="1"><i class="fa fa-fw fa-rotate" aria-hidden="true"></i> {{ __('buttons.check_plugin_updates') }}</a></li>
            @endif
            @if (can('company.settings.view'))
                <li><a href="{{ BASE_URL }}/setting/editCompanySettings#plugins"><i class="fa fa-fw fa-cog" aria-hidden="true"></i> {{ __('links.plugin_settings') }}</a></li>
            @endif
        </x-global::actions.dropdown>
    </x-slot:actions>
</x-global::layout.page-header>
