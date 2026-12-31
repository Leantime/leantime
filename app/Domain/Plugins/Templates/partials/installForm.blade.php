{{--
    The license key box in the plugin window: the version to install, the key and Install. The answer
    to installing takes its place.
--}}
@fragment('plugin-installation')
    @if (! empty($plugin->marketplaceId))
        @if (isset($formNotification) && ! empty($formNotification))
            <div class="tw-text-green-500">{!! $formNotification !!}</div>
        @else
            <div id="installForm{{ $plugin->marketplaceId }}" class="tw-contents">
                @if (! empty($formError))
                    <div class="tw-text-red-500 tw-w-full tw-order-first">{!! $formError !!}</div>
                @endif

                @if($isBundle === false)
                    <form
                    class="tw-flex tw-flex-wrap tw-gap-2 tw-items-center"
                    hx-post="{{ BASE_URL }}/hx/plugins/details/install"
                    hx-swap="outerHTML"
                    hx-indicator=".htmx-indicator-small, .htmx-loaded-content"
                    hx-target="#installForm{{ $plugin->marketplaceId }}"
                >
                    @php
                        if (isset($plugin->version)) {
                            unset($plugin->version);
                        }
                    @endphp
                    {{-- The license key has its own box below. --}}
                    @foreach (\Illuminate\Support\Arr::except((array) $plugin, ['license', 'gallery', 'pricingTiers']) as $prop => $value)
                        <input type="hidden" name="plugin[{{ $prop }}]" value="{{ is_array($value) || is_object($value) ? json_encode($value) : $value }}" />
                    @endforeach
                    <x-global::forms.select width="auto" class="!tw-mb-none !tw-py-[4px]" name="plugin[version]">
                        @foreach ($plugin->compatibility as $compatibility)
                            <option value="{{ $compatibility['version_number'] }}">{{ $compatibility['version_number'] }}</option>
                        @endforeach
                    </x-global::forms.select>
                    {{-- Required unless the plugin is installed with a key: the browser then says so right away, without a request.
                         hx-preserve keeps what was typed when the answer is an error; the server never sends the key back. --}}
                    <x-global::forms.text-input class="!tw-mb-none !tw-py-[4px] tw-min-w-0" id="licenseKey{{ $plugin->marketplaceId }}" hx-preserve="true" autocomplete="off" name="plugin[license]" :placeholder="__('label.license_key')"
                        :required="empty($licenseKeyStored)" :data-required-text="__('notification.plugin_license_key_required')"
                        oninvalid="this.setCustomValidity(this.dataset.requiredText)" oninput="this.setCustomValidity('')" />
                    <x-global::button
                        :tag="'button'"
                        :type="'secondary'"
                    >{{ __('buttons.install') }}</x-global::button>
                    <div class="htmx-indicator-small">
                        <x-global::loader id="loadingthis" size="25px" />
                    </div>
                </form>
                @if (empty($licenseKeyStored))
                    <div class="tw-text-sm tw-w-full">{!! sprintf(__('text.plugin_license_key_where'), e($licenseKeysUrl)) !!}</div>
                @endif
                @endif


            </div>
        @endif
    @else
        <span>{{ __('text.plugin_not_installable') }}</span>
    @endif
@endfragment
