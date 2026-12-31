{{-- Takes the place of a row's form while it waits for its turn or runs. --}}
<span class="plugin-busy" role="status" data-plugin-busy data-waiting="{{ __('text.plugin_waiting') }}" data-running="{{ $busy }}">
    <span class="plugin-busy-loader" aria-hidden="true"><x-global::loader size="20px" /></span>
    <span data-plugin-busy-text></span>
</span>
