{{--
    "Bought a bundle?": one place for its key, always the first section. The button installs every plugin with
    it, one after the other (pluginsController.js); a plugin with a key of its own in its box uses that. How it
    went stays here. Nothing is turned on. The box has no name, so its key is never sent from here.

    $canUseBundleKey  {@see \Leantime\Domain\Plugins\Services\PluginList::canUseBundleKey()}
--}}
<div class="plugin-bundle" data-plugin-bundle @if (! $canUseBundleKey) hidden @endif>
    <x-global::elements.section-header as="h2" class="plugin-section-title" :description="__('text.plugin_bundle_how')">
        {{ __('text.plugin_bought_bundle') }}
        <x-slot:actions>
            <form method="post" class="plugin-key-form" novalidate data-plugin-bundle-form data-ending="{{ __('text.plugin_key_ending') }}">
                <x-global::forms.text-input id="pluginBundleKey" autocomplete="off" spellcheck="false" autocapitalize="off" data-plugin-bundle-key
                    :placeholder="__('label.plugin_bundle_key')" :aria-label="__('label.plugin_bundle_key')" aria-describedby="pluginBundleError" :data-empty="__('text.plugin_bundle_key_missing')" />
                <x-global::forms.button contentRole="default" inputType="submit" data-plugin-bundle-install
                    :data-label="__('buttons.install_all')" :data-running="__('text.plugin_installing_all')">{{ __('buttons.install_all') }}</x-global::forms.button>
            </form>
            <span data-plugin-bundle-where>@include('plugins::partials.manage.whereIsMyKey')</span>
        </x-slot:actions>
    </x-global::elements.section-header>
    <div class="plugin-bundle-done" role="status" tabindex="-1" data-plugin-bundle-done data-text="{{ __('text.plugins_installed_of') }}"></div>
    <div id="pluginBundleError" class="plugin-error" role="alert" data-plugin-bundle-error></div>
</div>
