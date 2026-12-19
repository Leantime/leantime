{{--
    The first question for a Trello board whose lists Leantime doesn't know: are they the steps the
    work moves through (statuses), or groups of work (milestones)? Continue checks the rows again.
--}}
@php
    $lists = $structure['lists'] ?? [];
@endphp

<form method="post" action="{{ $provider->stepUrl('parse', $integrationId) }}">
    @include('connector::partials.checkState', ['except' => ['importLists']])

    {{-- No "of N": which questions come next depends on the answer. --}}
    <x-global::elements.section-header as="h3" :eyebrow="__('label.import_question_first')" :description="sprintf(__('text.import_lists_question'), implode(', ', $lists))">{{ __('headlines.import_lists_question') }}</x-global::elements.section-header>

    <x-global::elements.card>
        <fieldset>
            <legend class="sr-only">{{ __('headlines.import_lists_question') }}</legend>
            <div>
                <x-global::forms.radio name="importLists" value="statuses" required :description="__('text.import_lists_statuses')">{{ __('label.import_lists_statuses') }}</x-global::forms.radio>
            </div>
            <div>
                <x-global::forms.radio name="importLists" value="milestones" required :description="__('text.import_lists_milestones')">{{ __('label.import_lists_milestones') }}</x-global::forms.radio>
            </div>
        </fieldset>
    </x-global::elements.card>

    <div class="lt-form-actions">
        {{-- Back to matching keeps the matching, as on the other check screens (see integrationImport). --}}
        <x-global::forms.button inputType="submit" contentRole="tertiary" form="import-back-to-matching" formnovalidate>{{ __('buttons.back') }}</x-global::forms.button>
        <span class="lt-import-actions-end">
            <x-global::forms.button inputType="submit" contentRole="primary">{{ __('buttons.import_continue') }}</x-global::forms.button>
        </span>
    </div>
</form>
