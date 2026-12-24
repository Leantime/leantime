{{--
    A plugin that was just installed. It stays off until someone answers; leaving the page is "Not now".

    $plugin        InstalledPlugin
    $installedAs   The marketplace identifier it was installed with; empty for a folder someone copied in.
    $note          What turning it on changes for other people, or null.
    $showPictures  Whether pictures from the marketplace may load.
--}}
<x-global::elements.list-item lead="tile" :title="$plugin->name" class="plugin-row" id="plugin-{{ $plugin->foldername }}" data-plugin-row :data-plugin-installed="$installedAs">
    <x-slot:leading>@include('plugins::partials.picture', ['size' => 32])</x-slot:leading>

    {{ $plugin->description }}
    @if ($note)
        <div class="plugin-note" data-plugin-note>{{ $note }}</div>
    @endif

    <x-slot:trailing>
        <div class="plugin-question" role="group" aria-labelledby="pluginQuestion-{{ $plugin->id }}">
            <span class="plugin-question-text" id="pluginQuestion-{{ $plugin->id }}" tabindex="-1" data-plugin-focus>{{ __('text.plugin_turn_on_now') }}</span>
            <span class="plugin-question-answers">
                <x-global::forms.button contentRole="default" inputType="button" data-plugin-turn-on hx-post="{{ BASE_URL }}/hx/plugins/manage/enable" :hx-vals="json_encode(['id' => (int) $plugin->id])"
                    hx-target="closest [data-plugin-row]" hx-swap="outerHTML" hx-disabled-elt="#plugin-{{ $plugin->foldername }} .plugin-question-answers button">{{ __('buttons.enable') }}</x-global::forms.button>
                <x-global::forms.button contentRole="ghost" inputType="button" hx-get="{{ BASE_URL }}/hx/plugins/manage/row?id={{ (int) $plugin->id }}"
                    hx-target="closest [data-plugin-row]" hx-swap="outerHTML">{{ __('buttons.not_now') }}</x-global::forms.button>
            </span>
        </div>
    </x-slot:trailing>
</x-global::elements.list-item>
