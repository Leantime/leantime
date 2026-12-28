{{--
    A plugin that can be installed: from the marketplace with a license key, or from a folder someone
    copied in (no key).

    $plugin        MarketplacePlugin, or InstalledPlugin for a copied folder
    $problem       PluginProblem when installing failed.
    $showPictures  Whether pictures from the marketplace may load.
--}}
@php
    $isByHand = $plugin instanceof \Leantime\Domain\Plugins\Models\InstalledPlugin;
    $key = $isByHand ? $plugin->foldername : $plugin->identifier;
    $errorId = 'pluginError-'.$key;
    $fits = ! $isByHand || $plugin->compatible !== false;
    $button = empty($problem) ? __('buttons.install') : __('buttons.try_again');
@endphp
<x-global::elements.list-item lead="tile" :title="$plugin->name" class="plugin-row" id="plugin-{{ $key }}" data-plugin-row
    :data-plugin-never-in-bundles="! $isByHand && \Leantime\Domain\Plugins\Services\PluginList::isNeverInBundles((string) $plugin->identifier)"
    :data-plugin-ask="$isByHand ? null : BASE_URL.'/hx/plugins/manage/installed?identifier='.rawurlencode($plugin->identifier)">
    <x-slot:leading>@include('plugins::partials.picture', ['size' => 32])</x-slot:leading>

    {{ $isByHand ? $plugin->description : $plugin->excerpt }}
    @if (! $isByHand && $plugin->isFree())
        <div>{{ __('text.plugin_free') }} <a href="#/plugins/details/{{ $plugin->identifier }}">{{ __('links.plugin_get_free_key') }}</a></div>
    @endif
    @if (! $fits)
        <div>{{ $plugin->needsLeantime !== null
            ? sprintf(__('text.plugin_needs_leantime'), $plugin->needsLeantime, app(\Leantime\Core\Configuration\AppSettings::class)->appVersion)
            : sprintf(__('text.plugin_too_old'), app(\Leantime\Core\Configuration\AppSettings::class)->appVersion) }}</div>
    @endif
    @include('plugins::partials.manage.error', ['errorId' => $errorId, 'problem' => $problem ?? null])

    <x-slot:trailing>
        @if (! $fits)
            <x-global::elements.badge tone="muted">{{ __('label.plugin_incompatible') }}</x-global::elements.badge>
        @elseif ($isByHand)
            <div class="plugin-key" data-plugin-key>
                <form method="post" class="plugin-key-form" hx-post="{{ BASE_URL }}/hx/plugins/manage/install" hx-target="closest [data-plugin-row]" hx-swap="outerHTML" hx-sync="closest [data-plugin-queue]:queue all"
                    data-plugin-key-form data-failed="{{ __('text.plugin_no_answer') }}">
                    <input type="hidden" name="folder" value="{{ $plugin->foldername }}" />
                    <x-global::forms.button contentRole="default" inputType="submit" id="pluginInstall-{{ $key }}" :ariaLabel="$button.': '.$plugin->name">{{ $button }}</x-global::forms.button>
                </form>
                @include('plugins::partials.manage.busy', ['busy' => __('text.plugin_installing')])
            </div>
        @else
            @include('plugins::partials.manage.keyForm', [
                'action' => BASE_URL.'/hx/plugins/manage/install',
                'fields' => ['identifier' => $plugin->identifier],
                'button' => $button,
                'busy' => __('text.plugin_installing'),
            ])
        @endif
    </x-slot:trailing>
</x-global::elements.list-item>
