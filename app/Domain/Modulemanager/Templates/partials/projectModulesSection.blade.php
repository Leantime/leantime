{{--
    Project settings → Modules while "New settings layout" is on: the same form as projectModules.blade.php, in a box.
--}}
<form method="post" action="{{ BASE_URL }}/modulemanager/projectModules/{{ $projectId }}">
    <x-global::settings.section :title="__('headlines.project_modules')" :description="empty($modules) ? __('text.no_project_modules') : __('text.project_modules_intro')">
        @foreach ($modules as $module)
            <x-global::settings.row :title="$module['title']" :for="'module-'.$module['id']" :help="$module['description']" :icon="$module['icon']">
                <input type="hidden" name="modules[{{ $module['id'] }}]" value="0" />
                <x-global::forms.checkbox variant="toggle" :name="'modules['.$module['id'].']'" :id="'module-'.$module['id']" value="1" :checked="$module['enabled']" aria-describedby="module-{{ $module['id'] }}-help" />
            </x-global::settings.row>
        @endforeach
        @if (! empty($modules))
            <x-slot:footer>
                <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" />
            </x-slot:footer>
        @endif
    </x-global::settings.section>
</form>
