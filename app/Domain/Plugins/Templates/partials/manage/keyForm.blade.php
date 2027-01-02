{{--
    A license key box with its button. core JS (pluginsController.js) checks for an empty box, shows
    "Waiting" and "Installing", and empties the box once its key is used: after an error it says how that
    key ends, and the button tries it again. The server never sends a key back.

    $plugin   InstalledPlugin or MarketplacePlugin
    $key      Unique part of the ids.
    $action   The htmx address the key is posted to.
    $fields   Hidden fields: name => value.
    $button   The button's text.
    $busy     What it says while it runs.
    $errorId  Id of the element that holds the error.
--}}
<div class="plugin-key" data-plugin-key>
    {{-- method: without htmx the form still posts, so a key never ends up in an address. --}}
    <form method="post" class="plugin-key-form" hx-post="{{ $action }}" hx-target="closest [data-plugin-row]" hx-swap="outerHTML" hx-sync="closest [data-plugin-queue]:queue all" novalidate
        data-plugin-key-form data-empty="{{ __('text.plugin_install_key_missing') }}" data-failed="{{ __('text.plugin_no_answer') }}" data-again="{{ __('buttons.try_again') }}" data-ending="{{ __('text.plugin_key_ending') }}">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
        @endforeach
        <x-global::forms.text-input name="license" id="pluginKey-{{ $key }}" hx-preserve="true" autocomplete="off" spellcheck="false" autocapitalize="off"
            :placeholder="__('label.license_key')" :aria-label="sprintf(__('label.license_key_for'), $plugin->name)" :aria-describedby="$errorId" />
        <x-global::forms.button contentRole="default" inputType="submit" id="pluginInstall-{{ $key }}" :ariaLabel="$button.': '.$plugin->name">{{ $button }}</x-global::forms.button>
    </form>
    @include('plugins::partials.manage.busy', ['busy' => $busy])
</div>
