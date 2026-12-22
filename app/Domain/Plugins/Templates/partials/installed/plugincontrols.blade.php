@if($plugin->type !== "system")
    <div style="padding-top:10px; padding-left:0px;">
        @if (! empty($plugin->availableUpdate) && $plugin->id)
            {{-- Uses the license key the plugin was installed with; a version that fails to load is rolled back. --}}
            <div class="tw-mb-xs">
                <x-global::elements.badge tone="info" icon="fa fa-arrow-up">{{ sprintf(__('label.plugin_update_available'), $plugin->availableUpdate) }}</x-global::elements.badge>
                <a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="update" data-post-value="{{ $plugin->id }}"><i class="fa fa-download"></i> {{ __('buttons.update_plugin') }}</a>
            </div>
        @endif

        @if (! empty($plugin->renewalUpdate))
            {{-- The license key doesn't get this version: its updates plan ended before the release. The installed version keeps working. --}}
            {{-- The end date is a calendar day, not a moment: it is set on "now" in the user's timezone, so no timezone moves it to the next day. --}}
            <div class="tw-mb-xs">
                <x-global::elements.badge tone="warning" icon="fa fa-arrow-up">{{ sprintf(__('label.plugin_update_available'), $plugin->renewalUpdate) }}</x-global::elements.badge>
                <a href="{{ $plugin->renewUrl }}" target="_blank" rel="noopener"><i class="fa fa-rotate"></i> {{ __('buttons.renew_plugin_updates') }}</a>
                <div class="tw-text-sm tw-mt-xs">{{ sprintf(__('text.plugin_update_needs_renewal'), dtHelper()->userNow()->setDate(...array_map('intval', explode('-', $plugin->updatesEndedOn)))->formatDateForUser()) }}</div>
            </div>
        @endif

        @if ($plugin->compatible === false)
            {{-- Core doesn't load it on this Leantime version (enabled or not), so it can't be enabled. --}}
            <x-global::elements.badge tone="danger" icon="fa fa-triangle-exclamation">{{ __('label.plugin_incompatible') }}</x-global::elements.badge>
            <div class="tw-text-sm tw-mt-xs tw-mb-xs">{{ $plugin->needsLeantime !== null
                ? sprintf(__('text.plugin_problem_needs_newer_leantime'), $plugin->needsLeantime, app(\Leantime\Core\Configuration\AppSettings::class)->appVersion)
                : sprintf(__('text.plugin_incompatible_hint'), $plugin->requires) }}</div>
        @endif

        @if (!$plugin->enabled)
            @if ($plugin->compatible !== false)
                <a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="enable" data-post-value="{{ $plugin->id }}" class=""><i class="fa-solid fa-plug-circle-check"></i> {{ __('buttons.enable') }}</a> |
            @endif
            {{-- Remove can run the plugin's own clean-up, which can delete its data. For a marketplace plugin the saved
                 license key goes too. Neither question promises that the data stays. --}}
            <a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="remove" data-post-value="{{ $plugin->id }}"
               data-post-confirm="{{ sprintf(__($plugin->type === 'marketplace' ? 'text.plugin_remove_confirm_marketplace' : 'text.plugin_remove_confirm'), html_entity_decode($plugin->name)) }}" class="delete"><i class="fa fa-trash"></i> {{ __('buttons.remove')  }}</a>
        @else
            <a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="disable" data-post-value="{{ $plugin->id }}" class="delete"><i class="fa-solid fa-plug-circle-xmark"></i> {{ __('buttons.disable')  }}</a>
        @endif

        @if ($plugin->enabled && $plugin->compatible !== false && file_exists(APP_ROOT . '/app/Plugins/' . $plugin->foldername . '/Controllers/Settings.php'))
            <a href="{{ BASE_URL }}/{{ $plugin->foldername }}/settings"><i class="fa fa-cog"></i> {{ __('label.settings') }}</a>
        @endif
    </div>
@else
    <p>{{ __('text.system_plugin_locked') }}</p>
@endif
