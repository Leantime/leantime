{{--
    An installed plugin: its name, whether it is on, and the one thing it may need. Opened: where to
    find it, what it does, its version and its key.

    $plugin        InstalledPlugin
    $showPictures  Whether pictures from the marketplace may load.
    $problem       Why it could not be turned on just now: {@see \Leantime\Domain\Plugins\Services\Plugins::lastEnableProblem()}.
    $keyProblem    PluginProblem when another key was refused just now.
    $keySaved      Another key was saved just now.
    $installedAs   Installed just now: the marketplace identifier it was installed with, or empty for a folder
                   someone copied in. "Turn on all" is about these.
    $loadAgain     Just turned on: ask for this row once more, now that the plugin is loaded.
    $pluginsReadOnly  Plugins can only be turned on and off here (LEAN_PLUGINS_READ_ONLY).
--}}
@php
    $appVersion = app(\Leantime\Core\Configuration\AppSettings::class)->appVersion;
    $isSystem = $plugin->type === 'system';
    $isMarketplace = $plugin->type === 'marketplace';
    $fits = $plugin->compatible !== false;
    $problem ??= null;
    $filesMissing = $plugin->filesMissing === true;
    $hasKey = $isMarketplace && trim((string) $plugin->license) !== '';
    // Its files can only come back with a key: the one it has ("Install again"), or a new one.
    $canChangeKey = $isMarketplace && ! ($filesMissing && $pluginsReadOnly);
    $needsKey = $canChangeKey && (! empty($keyProblem) || ($filesMissing && ! $hasKey) || ($problem !== null && \Leantime\Domain\Plugins\Models\PluginProblem::needsKey($problem['problem'])));
    $key = 'installed-'.($plugin->id ?? $plugin->foldername);

    // The small line under the name: what needs an answer. The button next to it is the answer.
    // The end date is a calendar day: it is set on "now" in the user's timezone, so no timezone moves it.
    $line = match (true) {
        $filesMissing && $pluginsReadOnly => __('text.plugin_files_missing_read_only'),
        $filesMissing && $hasKey => __('text.plugin_files_missing_install_again'),
        $filesMissing && $isMarketplace => __('text.plugin_files_missing_paste_key'),
        $filesMissing => __('text.plugin_files_missing_copy'),
        $problem !== null => $problem['message'],
        ! $fits && $plugin->needsLeantime !== null => sprintf(__('text.plugin_needs_leantime'), $plugin->needsLeantime, $appVersion),
        ! $fits => sprintf(__('text.plugin_too_old'), $appVersion),
        $isSystem => __('text.system_plugin_locked'),
        $plugin->renewalUpdate !== null && $plugin->availableUpdate === null => sprintf(__('text.plugin_update_needs_renewal'), dtHelper()->userNow()->setDate(...array_map('intval', explode('-', (string) $plugin->updatesEndedOn)))->formatDateForUser()),
        default => null,
    };
    $isNew = isset($installedAs);
    $turnOn = $problem !== null ? __('buttons.try_again') : __('buttons.enable');
    $turnOnNote = $plugin->enabled ? null : $plugin->turnOnNote;
    // The button says that it is off. Without that button the words do.
    $canTurnOn = ! $filesMissing && ! $isSystem && ! $plugin->enabled && $fits && $plugin->availableUpdate === null && ($problem['problem'] ?? '') !== 'too_many_users';
@endphp
<li class="plugin-row" id="plugin-{{ $plugin->foldername }}" data-plugin-row @if ($isNew) data-plugin-installed="{{ $installedAs }}" @endif @if ($turnOnNote) data-plugin-note @endif
    @if (! empty($loadAgain)) hx-get="{{ BASE_URL }}/hx/plugins/manage/row?id={{ (int) $plugin->id }}" hx-trigger="load" hx-swap="outerHTML" @endif>
    <x-global::elements.accordion size="sm" row class="plugin-installed" :open="$needsKey || ! empty($keySaved)">
        <x-slot:title>
            <span class="plugin-title">
                @include('plugins::partials.picture', ['size' => 32])
                <span class="plugin-title-text">
                    <span>{{ $plugin->name }}</span>
                    @if ($line)
                        <span class="lt-accordion-subtitle">{{ $line }}</span>
                    @endif
                    {{-- What turning it on changes for other people: also next to another line. --}}
                    @if ($turnOnNote)
                        <span class="lt-accordion-subtitle">{{ $turnOnNote }}</span>
                    @endif
                </span>
            </span>
        </x-slot:title>

        <x-slot:actions>
            @if ($filesMissing)
                <x-global::elements.badge tone="warning">{{ __('label.plugin_files_missing') }}</x-global::elements.badge>
            @elseif (! $fits)
                <x-global::elements.badge tone="muted">{{ __('label.plugin_incompatible') }}</x-global::elements.badge>
            @elseif ($plugin->enabled)
                <span class="plugin-state plugin-state--on"><i class="fa fa-circle-check" aria-hidden="true"></i> {{ __('label.plugin_on') }}</span>
            @else
                <span id="pluginState-{{ $key }}" @class(['plugin-state', 'sr-only' => $canTurnOn])>{{ $isNew && $problem === null && empty($keySaved) ? __('notification.plugin_install_success').'. ' : '' }}{{ __('label.plugin_off') }}</span>
            @endif

            @if ($filesMissing && $hasKey && ! $pluginsReadOnly)
                <span class="plugin-action plugin-key" data-plugin-key>
                    <form method="post" class="plugin-key-form" hx-post="{{ BASE_URL }}/hx/plugins/manage/installAgain" hx-target="closest [data-plugin-row]" hx-swap="outerHTML" hx-sync="closest [data-plugin-queue]:queue all"
                        data-plugin-key-form data-failed="{{ __('text.plugin_no_answer') }}">
                        <input type="hidden" name="id" value="{{ (int) $plugin->id }}" />
                        <x-global::forms.button contentRole="default" inputType="submit" id="pluginInstall-again-{{ (int) $plugin->id }}" :ariaLabel="__('buttons.install_again').': '.$plugin->name">{{ __('buttons.install_again') }}</x-global::forms.button>
                    </form>
                    @include('plugins::partials.manage.busy', ['busy' => __('text.plugin_installing')])
                </span>
            @elseif ($filesMissing)
                <span class="plugin-action"></span>
            @elseif ($isSystem)
                <span class="plugin-action"></span>
            @elseif ($plugin->availableUpdate !== null)
                {{-- Uses the license key the plugin was installed with; a version that fails to load is rolled back. --}}
                <span class="plugin-action">
                    <x-global::forms.button contentRole="default" inputType="button" data-post-field="update" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-value="{{ $plugin->id }}">{{ sprintf(__('buttons.update_plugin_to'), $plugin->availableUpdate) }}</x-global::forms.button>
                </span>
            @elseif ($problem !== null && $problem['problem'] === 'too_many_users')
                <span class="plugin-action">
                    <x-global::forms.button tag="a" contentRole="default" :link="$problem['accountUrl']" target="_blank" rel="noopener noreferrer">{{ __('links.upgrade_plugin_license') }}</x-global::forms.button>
                </span>
            @elseif ($canTurnOn && $isNew)
                {{-- In place, so what was just installed stays in view. --}}
                <span class="plugin-action">
                    <x-global::forms.button contentRole="default" inputType="button" data-plugin-turn-on :data-plugin-focus="empty($keySaved) ? '' : null" :ariaLabel="$turnOn.': '.$plugin->name" aria-describedby="pluginState-{{ $key }}"
                        hx-post="{{ BASE_URL }}/hx/plugins/manage/enable" :hx-vals="json_encode(['id' => (int) $plugin->id, 'installedAs' => $installedAs])" hx-target="closest [data-plugin-row]" hx-swap="outerHTML" hx-disabled-elt="this">{{ $turnOn }}</x-global::forms.button>
                </span>
            @elseif ($canTurnOn)
                <span class="plugin-action">
                    <x-global::forms.button contentRole="default" inputType="button" :ariaLabel="$turnOn.': '.$plugin->name" data-post-field="enable" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-value="{{ $plugin->id }}">{{ $turnOn }}</x-global::forms.button>
                </span>
            @elseif ($plugin->renewalUpdate !== null)
                <span class="plugin-action">
                    <x-global::forms.button tag="a" contentRole="default" :link="$plugin->renewUrl" target="_blank" rel="noopener noreferrer">{{ __('buttons.renew_plugin_updates') }}</x-global::forms.button>
                </span>
            @else
                <span class="plugin-action"></span>
            @endif

            @if (! $isSystem && ($plugin->enabled || ! $pluginsReadOnly))
                <x-global::actions.dropdown keyboard menuClass="pull-right" :ariaLabel="sprintf(__('label.plugin_actions'), $plugin->name)">
                    @if ($plugin->enabled)
                        <li><a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="disable" data-post-value="{{ $plugin->id }}"><i class="fa fa-fw fa-power-off" aria-hidden="true"></i> {{ __('buttons.disable') }}</a></li>
                    @endif
                    @if ($plugin->enabled && $fits && ! $filesMissing && $plugin->hasSettingsPage())
                        <li><a href="{{ BASE_URL }}/{{ $plugin->foldername }}/settings"><i class="fa fa-fw fa-cog" aria-hidden="true"></i> {{ __('label.settings') }}</a></li>
                    @endif
                    {{-- A plugin that is on can't be deleted, so Delete offers to turn it off first. The other question
                         says it can delete data: the plugin's own clean-up decides that. --}}
                    @if (! $pluginsReadOnly)
                        <li><a href="javascript:void(0);" data-post-url="{{ BASE_URL }}/plugins/myapps" data-post-field="{{ $plugin->enabled ? 'disable' : 'remove' }}" data-post-value="{{ $plugin->id }}"
                            data-post-confirm="{{ sprintf(__(match (true) {
                                $plugin->enabled => 'text.plugin_remove_turn_off_first',
                                $isMarketplace => 'text.plugin_remove_confirm_marketplace',
                                default => 'text.plugin_remove_confirm',
                            }), $plugin->name) }}" class="delete"><i class="fa fa-fw fa-trash" aria-hidden="true"></i> {{ __('buttons.delete') }}</a></li>
                    @endif
                </x-global::actions.dropdown>
            @endif
        </x-slot:actions>

        <x-global::elements.details-list layout="inline" class="plugin-details">
            @if ($plugin->place !== null)
                <x-global::elements.details-list.item :label="__('label.plugin_where')">
                    @if ($plugin->place['url'])<a href="{{ $plugin->place['url'] }}">@endif
                    @foreach ($plugin->place['path'] as $step){{ $loop->first ? '' : ' > ' }}{{ $step }}@endforeach
                    @if ($plugin->place['url'])</a>@endif
                </x-global::elements.details-list.item>
            @endif
            @if ($plugin->description !== '')
                <x-global::elements.details-list.item :label="__('label.plugin_what')">{{ $plugin->description }}</x-global::elements.details-list.item>
            @endif
            <x-global::elements.details-list.item :label="__('text.version')">{{ $plugin->version }}</x-global::elements.details-list.item>
            @if ($isMarketplace)
                <x-global::elements.details-list.item :label="__('label.plugin_key')">
                    <span class="plugin-key-text">{{ match (true) {
                        $plugin->licenseKeyEnding() !== null => sprintf(__('text.plugin_key_ending'), $plugin->licenseKeyEnding()),
                        trim((string) $plugin->license) !== '' => __('text.plugin_key_saved'),
                        default => __('text.plugin_key_none'),
                    } }}</span>
                    @if ($canChangeKey)
                        <button type="button" class="plugin-link-button" data-plugin-key-toggle aria-expanded="{{ $needsKey ? 'true' : 'false' }}" aria-controls="pluginKeyBox-{{ $key }}">{{ __('buttons.change_plugin_key') }}</button>
                    @endif
                    @if (! empty($keySaved))
                        <span role="status" class="plugin-state plugin-state--on" tabindex="-1" data-plugin-focus><i class="fa fa-circle-check" aria-hidden="true"></i> {{ __('text.plugin_key_changed') }}</span>
                    @endif
                    @if ($canChangeKey)
                        <div id="pluginKeyBox-{{ $key }}" class="plugin-key-box" @if (! $needsKey) hidden @endif>
                            @include('plugins::partials.manage.keyForm', [
                                'action' => BASE_URL.'/hx/plugins/manage/changeKey',
                                'fields' => ['id' => (int) $plugin->id] + ($isNew ? ['installedAs' => $installedAs] : []),
                                'button' => __('buttons.save'),
                                'busy' => __('text.plugin_checking_key'),
                                'errorId' => 'pluginError-'.$key,
                            ])
                            @include('plugins::partials.manage.error', ['errorId' => 'pluginError-'.$key, 'problem' => $keyProblem ?? null])
                        </div>
                    @endif
                </x-global::elements.details-list.item>
            @endif
            @if ($problem !== null)
                @php
                    $help = $problem['helpUrl'] ? '' : $tpl->dispatchTplFilter('problemHelp', '', ['problem' => $problem['help']]);
                @endphp
                @if ($problem['helpUrl'] || $help !== '')
                    <x-global::elements.details-list.item :label="__('label.plugin_help')">
                        @if ($problem['helpUrl'])
                            <a href="{{ $problem['helpUrl'] }}" target="_blank" rel="noopener noreferrer">{{ __('links.plugin_problem_help') }}</a>
                        @else
                            {!! $help !!}
                        @endif
                    </x-global::elements.details-list.item>
                @endif
            @endif
        </x-global::elements.details-list>
    </x-global::elements.accordion>
</li>
