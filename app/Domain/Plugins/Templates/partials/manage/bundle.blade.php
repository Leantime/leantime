{{--
    "Bought a bundle?": one place for its key, always the first section. pluginsController.js puts the key in
    the empty boxes of the list, and the button installs every plugin with a key, one after the other. How it
    went stays here. Nothing is turned on. The box has no name, so its key is never sent from here.

    $canUseBundleKey  {@see \Leantime\Domain\Plugins\Services\PluginList::canUseBundleKey()}
--}}
<div class="plugin-bundle" data-plugin-bundle @if (! $canUseBundleKey) hidden @endif>
    <x-global::elements.section-header as="h2" class="plugin-section-title" :description="__('text.plugin_bundle_how')">
        {{ __('text.plugin_bought_bundle') }}
        <x-slot:actions>
            <span data-plugin-bundle-where>@include('plugins::partials.manage.whereIsMyKey')</span>
            <form method="post" class="plugin-key-form" novalidate data-plugin-bundle-form>
                <x-global::forms.text-input id="pluginBundleKey" autocomplete="off" spellcheck="false" autocapitalize="off" data-plugin-bundle-key
                    :placeholder="__('label.plugin_bundle_key')" :aria-label="__('label.plugin_bundle_key')" aria-describedby="pluginBundleError" :data-empty="__('text.plugin_bundle_key_missing')" />
                <x-global::forms.button contentRole="default" inputType="submit" data-plugin-bundle-install
                    :data-label="__('buttons.install_all')" :data-running="__('text.plugin_installing_all')">{{ __('buttons.install_all') }}</x-global::forms.button>
            </form>
        </x-slot:actions>
    </x-global::elements.section-header>
    <div class="plugin-bundle-done" role="status" tabindex="-1" data-plugin-bundle-done data-text="{{ __('text.plugins_installed_of') }}"></div>
    <div id="pluginBundleError" class="plugin-error" role="alert" data-plugin-bundle-error></div>
</div>
