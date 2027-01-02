{{-- Step 2 of the full import: what is in the file, and what it replaces. --}}
<x-global::elements.section-header as="h2" :description="__('text.import_everything_check')">{{ __('headlines.import_everything_check') }}</x-global::elements.section-header>

<div class="lt-move-route">
    <x-global::elements.card compact tone="muted"><small>{{ __('label.import_everything_from') }}</small><strong>{{ $about['source'] }}</strong></x-global::elements.card>
    <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
    <x-global::elements.card compact tone="accent"><small>{{ __('label.import_everything_to') }}</small><strong>{{ BASE_URL }}</strong></x-global::elements.card>
</div>

<x-global::elements.details-list layout="inline" :items="[
    __('label.import_everything_people') => number_format($about['counts']['people'] ?? 0),
    __('label.import_everything_projects') => number_format($about['counts']['projects'] ?? 0),
    __('label.import_everything_todos') => number_format($about['counts']['todos'] ?? 0),
    __('label.import_everything_boardItems') => number_format($about['counts']['boardItems'] ?? 0),
    __('label.import_everything_comments') => number_format($about['counts']['comments'] ?? 0),
    __('label.import_everything_files') => number_format($about['uploads']),
] + ($about['admins'] === [] ? [] : [__('label.import_everything_admins') => implode(', ', $about['admins'])])" />
@if ($about['missingRoles'] !== [])
    <x-global::feedback.alert tone="warning" :title="__('headlines.import_everything_roles')">{{ \Leantime\Domain\Connector\Services\FullImportRun::missingRolesText('text.import_everything_roles', $about['missingRoles']) }}</x-global::feedback.alert>
@endif
@if (! empty($about['notIncluded']['missingFiles']) && is_array($about['notIncluded']['missingFiles']))
    <p>{{ sprintf(__('text.import_everything_missing_files'), implode(', ', array_filter($about['notIncluded']['missingFiles'], 'is_string'))) }}</p>
@endif
@if ($about['unknown'] !== [])
    <p>{{ \Leantime\Domain\Connector\Services\FullImportRun::unknownText($about['unknown']) }}</p>
@endif

<form method="post" action="{{ BASE_URL }}/connector/fullImport" class="lt-move-confirm" data-full-import="check">
    <x-global::forms.checkbox name="replace" value="1" required>{{ sprintf(__('label.import_everything_confirm'), $replaced['projects'], $replaced['todos']) }}</x-global::forms.checkbox>
    <p role="status" data-full-import-wait="{{ __('text.import_everything_wait_import') }}"></p>
    <div class="lt-form-actions">
        <x-global::forms.button inputType="submit" contentRole="tertiary" name="step" value="cancel" formnovalidate>{{ __('buttons.cancel') }}</x-global::forms.button>
        <x-global::forms.button inputType="submit" contentRole="primary" name="step" value="import">{{ __('buttons.import_everything') }}</x-global::forms.button>
    </div>
</form>
