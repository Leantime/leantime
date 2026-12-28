@extends($layout)

@section('content')

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.import_everything') }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>
        {!! $tpl->displayNotification() !!}

        <x-global::elements.section-header as="h5">{{ __('headlines.import_everything_found') }}</x-global::elements.section-header>
        <x-global::elements.details-list layout="inline" :items="[
            __('label.import_everything_from') => $about['source'],
            __('label.import_everything_people') => number_format($about['counts']['people'] ?? 0),
            __('label.import_everything_projects') => number_format($about['counts']['projects'] ?? 0),
            __('label.import_everything_todos') => number_format($about['counts']['todos'] ?? 0),
            __('label.import_everything_board_items') => number_format($about['counts']['boardItems'] ?? 0),
            __('label.import_everything_comments') => number_format($about['counts']['comments'] ?? 0),
            __('label.import_everything_files') => number_format($about['uploads']),
        ]" />

        @if (! empty($about['notIncluded']['missingFiles']) && is_array($about['notIncluded']['missingFiles']))
            <p>{{ sprintf(__('text.import_everything_missing_files'), implode(', ', array_filter($about['notIncluded']['missingFiles'], 'is_string'))) }}</p>
        @endif
        @if ($about['unknown'] !== [])
            <p>{{ \Leantime\Domain\Connector\Services\FullImportRun::unknownText($about['unknown']) }}</p>
        @endif
    </x-global::layout.content-box>

    <x-global::layout.content-box>
        <x-global::elements.section-header as="h5">{{ __('headlines.import_everything_next') }}</x-global::elements.section-header>
        <ul>
            <li>{{ sprintf(__('text.import_everything_replaces'), $replaced['projects'], $replaced['todos']) }}</li>
            <li>{{ __('text.import_everything_owner') }}</li>
            <li>{{ __('text.import_everything_passwords') }}</li>
            <li>{{ __('text.import_everything_invited') }}</li>
        </ul>

        <form method="post" action="{{ BASE_URL }}/connector/fullImport">
            <x-global::forms.field>
                <x-global::forms.checkbox name="replace" required>{{ __('label.import_everything_confirm') }}</x-global::forms.checkbox>
            </x-global::forms.field>
            <x-global::forms.button inputType="submit" contentRole="primary" name="step" value="import">{{ __('buttons.import_everything') }}</x-global::forms.button>
            <x-global::forms.button inputType="submit" contentRole="secondary" name="step" value="cancel" formnovalidate>{{ __('buttons.cancel') }}</x-global::forms.button>
        </form>
    </x-global::layout.content-box>
</div>

@endsection
