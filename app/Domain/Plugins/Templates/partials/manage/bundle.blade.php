{{--
    "Bought a bundle?": one place for its key, above the plugins that can be installed. pluginsController.js
    puts the key in the empty boxes below, and the button installs every plugin with a key, one after the
    other. Nothing is turned on. The box has no name, so its key is never sent from here.
--}}
<x-global::elements.list-item as="div" lead="tile" icon="fa fa-key" tone="accent" :title="__('text.plugin_bought_bundle')" class="plugin-row plugin-bundle" data-plugin-bundle>
    <span data-plugin-bundle-how>{{ __('text.plugin_bundle_how') }}</span>
    <div role="status" data-plugin-bundle-done data-text="{{ __('text.plugins_installed_of') }}"></div>
    <div id="pluginBundleError" class="plugin-error" role="alert" data-plugin-bundle-error></div>

    <x-slot:trailing>
        <form method="post" class="plugin-key-form" novalidate data-plugin-bundle-form>
            <x-global::forms.text-input id="pluginBundleKey" autocomplete="off" spellcheck="false" autocapitalize="off" data-plugin-bundle-key
                :placeholder="__('label.plugin_bundle_key')" :aria-label="__('label.plugin_bundle_key')" aria-describedby="pluginBundleError" :data-empty="__('text.plugin_bundle_key_missing')" />
            <x-global::forms.button contentRole="default" inputType="submit" data-plugin-bundle-install
                :data-one="__('buttons.install')" :data-many="__('buttons.install_plugins')" :data-running="__('text.plugin_installing_all')">{{ __('buttons.install') }}</x-global::forms.button>
        </form>
    </x-slot:trailing>
</x-global::elements.list-item>
