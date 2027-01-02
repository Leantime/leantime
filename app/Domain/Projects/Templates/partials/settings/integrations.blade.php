{{-- Project settings → Integrations: one row per chat app, open it for its fields. Each app is its own form. --}}
@php
    $discordUrls = [$discordWebhookURL1 ?? '', $discordWebhookURL2 ?? '', $discordWebhookURL3 ?? ''];

    // [name, icon, how-to text, name of its Save button, the value that says it is set up, fields: name => [label, value, placeholder]]
    $chatApps = [
        ['Mattermost', 'fa fa-comments', 'text.mattermost_instructions', 'mattermostSave', $mattermostWebhookURL, [
            'mattermostWebhookURL' => [__('label.webhook_url'), $mattermostWebhookURL, ''],
        ]],
        ['Slack', 'fa-brands fa-slack', 'text.slack_instructions', 'slackSave', $slackWebhookURL, [
            'slackWebhookURL' => [__('label.webhook_url'), $slackWebhookURL, ''],
        ]],
        ['Zulip', 'fa fa-comment-dots', 'text.zulip_instructions', 'zulipSave', $zulipHook['zulipURL'], [
            'zulipURL' => [__('label.base_url'), $zulipHook['zulipURL'], __('input.placeholders.zulip_url')],
            'zulipEmail' => [__('label.bot_email'), $zulipHook['zulipEmail'], ''],
            'zulipBotKey' => [__('label.botkey'), $zulipHook['zulipBotKey'], ''],
            'zulipStream' => [__('label.stream'), $zulipHook['zulipStream'], ''],
            'zulipTopic' => [__('label.topic'), $zulipHook['zulipTopic'], ''],
        ]],
        ['Telegram', 'fa-brands fa-telegram', 'text.telegram_instructions', 'telegramSave', $telegramHook['telegramBotToken'], [
            'telegramBotToken' => [__('label.botkey'), $telegramHook['telegramBotToken'], ''],
            'telegramChatId' => [__('label.telegram_chat_id'), $telegramHook['telegramChatId'], __('input.placeholders.telegram_chat_id')],
            'telegramTopicId' => [__('label.telegram_topic_id'), $telegramHook['telegramTopicId'], __('input.placeholders.telegram_topic_id')],
        ]],
        ['Discord', 'fa-brands fa-discord', 'text.discord_instructions', 'discordSave', implode('', $discordUrls), [
            'discordWebhookURL1' => [__('label.webhook_url').' 1', $discordUrls[0], __('input.placeholders.discord_url')],
            'discordWebhookURL2' => [__('label.webhook_url').' 2', $discordUrls[1], __('input.placeholders.discord_url')],
            'discordWebhookURL3' => [__('label.webhook_url').' 3', $discordUrls[2], __('input.placeholders.discord_url')],
        ]],
    ];
@endphp

@if ($projectMuteCount > 0)
    <x-global::feedback.alert icon="fa fa-bell-slash">{!! sprintf(__('label.project_mute_count'), $projectMuteCount) !!}</x-global::feedback.alert>
@endif

<x-global::settings.section icon="fa fa-plug" :title="__('headlines.chat_app_updates')" :description="__('text.chat_app_updates_help')">
    @foreach ($chatApps as [$name, $icon, $howTo, $saveName, $setUpValue, $fields])
        <li>
            {{-- The one that was just saved stays open, so a missing field can be filled in right away. --}}
            <x-global::elements.accordion row size="sm" lead="tile" :title="$name" :icon="$icon" :open="request()->has($saveName)">
                <x-slot:actions>
                    @if (trim((string) $setUpValue) !== '')
                        <x-global::elements.badge tone="success" dot>{{ __('label.active') }}</x-global::elements.badge>
                    @else
                        <x-global::elements.badge tone="muted">{{ __('label.not_set_up') }}</x-global::elements.badge>
                    @endif
                </x-slot:actions>
                <div class="lt-settings-integration">
                    <p>{!! __($howTo) !!}</p>
                    <form action="{{ BASE_URL }}/projects/showProject/{{ $project['id'] }}#integrations" method="post" data-lt-save-in-place>
                        @foreach ($fields as $field => [$label, $value, $placeholder])
                            <x-global::forms.field :for="$field" :label="$label">
                                <x-global::forms.text-input width="full" name="{{ $field }}" id="{{ $field }}" placeholder="{{ $placeholder }}" value="{{ $value }}" />
                            </x-global::forms.field>
                        @endforeach
                        <x-global::forms.button tag="input" inputType="submit" contentRole="primary" :labelText="__('buttons.save')" name="{{ $saveName }}" />
                    </form>
                </div>
            </x-global::elements.accordion>
        </li>
    @endforeach
</x-global::settings.section>
