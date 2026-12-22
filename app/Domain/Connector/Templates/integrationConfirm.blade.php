@extends($layout)

@section('content')

@php
    $provider = $provider ?? null;

    /** @var \Leantime\Domain\Connector\Models\ImportResult|null $importResult */
    $importResult = $importResult ?? null;
    $imported = $importResult?->imported ?? 0;
    $failed = $importResult?->failedCount() ?? 0;
    // Every saved row, Jira's epics saved as milestones too, for a partly failed import.
    $saved = $importResult?->savedCount() ?? 0;
    $importedEntity = $importedEntity ?? '';
    $importedProjects = $importedProjects ?? [];
    $succeeded = $importResult === null || $importResult->isSuccessful();

    // "3 to-dos imported into Website Redesign"; other imports say how many rows came in.
    $kind = in_array($importedEntity, ['tickets', 'milestones'], true) ? $importedEntity : 'rows';
    $updated = $importResult?->updated ?? 0;
    // Jira's epics as milestones and the sprints made for the file: "Also 2 milestones and 3 new sprints."
    $milestones = $importResult?->milestones ?? 0;
    $sprints = $importResult?->sprints ?? 0;
    // Only epics: the milestones are the result, said as "updated" when the file was imported before.
    if ($imported === 0 && $milestones > 0) {
        [$kind, $imported, $updated, $milestones] = ['milestones', $milestones, $importResult->milestonesUpdated, 0];
    }
    $newProjects = count($importResult?->projects ?? []);
    $newStatuses = $importResult?->statuses ?? 0;
    $also = array_filter([
        $newProjects > 0 ? sprintf(__($newProjects === 1 ? 'text.import_done_also_projects_one' : 'text.import_done_also_projects'), $newProjects) : null,
        $milestones > 0 ? sprintf(__($milestones === 1 ? 'text.import_done_also_milestones_one' : 'text.import_done_also_milestones'), $milestones) : null,
        $sprints > 0 ? sprintf(__($sprints === 1 ? 'text.import_done_also_sprints_one' : 'text.import_done_also_sprints'), $sprints) : null,
        $newStatuses > 0 ? sprintf(__($newStatuses === 1 ? 'text.import_done_also_statuses_one' : 'text.import_done_also_statuses'), $newStatuses) : null,
    ]);
    // "2 to-dos updated in Website Redesign" when every row changed an existing one.
    $verb = $imported > 0 && $updated === $imported ? '_updated' : '';
    $title = count($importedProjects) === 1
        ? sprintf(__('text.import_done_'.$kind.$verb.($imported === 1 ? '_one' : '').'_into'), $imported, reset($importedProjects))
        : sprintf(__('text.import_done_'.$kind.$verb.($imported === 1 ? '_one' : '')), $imported);
    // Some new, some updated: "1 new, 2 updated."
    $mix = $updated > 0 && $updated < $imported ? sprintf(__('text.import_done_mix'), $imported - $updated, $updated) : null;
@endphp

<x-global::layout.page-header icon="fa-solid fa-circle-nodes">
    {{ __('headlines.integrations') }} / {{ $provider->name }}
</x-global::layout.page-header>

{!! $tpl->displayNotification() !!}

<div class="maincontent">
    <x-global::layout.content-box>
        @include('connector::submodules.importProgress', ['currentStep' => 'import', 'allStepsDone' => $succeeded])

        @if ($succeeded)
            <x-global::elements.empty-state icon="fa fa-circle-check" titleAs="h3" :title="$importResult !== null ? $title : __('headlines.integration_success')" class="lt-import-done">
                @if ($mix !== null)
                    {{ $mix }}
                @endif
                @if ($also !== [])
                    {{ sprintf(__('text.import_done_also'), implode(__('text.import_done_also_and'), $also)) }}
                @endif
                @if (count($importedProjects) > 1)
                    {{ sprintf(__('text.import_done_projects'), implode(', ', $importedProjects)) }}
                @endif
                {{-- What plugins did with the import ("… on each to-do's Custom Fields tab"). --}}
                @foreach ($importResult?->notes ?? [] as $note)
                    <span class="lt-import-note">{{ $note }}</span>
                @endforeach
                <x-slot:actions>
                    @if (count($importedProjects) === 1 && (int) array_key_first($importedProjects) > 0)
                        <x-global::forms.button tag="a" link="{{ BASE_URL }}/projects/changeCurrentProject/{{ array_key_first($importedProjects) }}" contentRole="primary">{{ sprintf(__('buttons.import_open_project'), reset($importedProjects)) }}</x-global::forms.button>
                    @endif
                    <x-global::forms.button tag="a" :link="$provider->stepUrl('connect')" contentRole="secondary">{{ __('buttons.import_another_file') }}</x-global::forms.button>
                </x-slot:actions>
            </x-global::elements.empty-state>
            @include('connector::partials.importSkipped')
        @else
            {{-- Some rows came in (warning) or none did (danger); each failed row with its sheet row number. --}}
            <x-global::feedback.alert
                :tone="$saved > 0 ? 'warning' : 'danger'"
                :title="$saved > 0 ? __('headlines.integration_partial') : __('headlines.integration_failed')"
            >
                <p>{{ $saved > 0 ? sprintf(__('text.integration_partial'), $saved, $failed) : __('text.integration_failed') }}</p>
                <ul>
                    @foreach ($importResult->failures as $failure)
                        <li>{{ sprintf(__('notification.import_row_failed'), $failure['row'], $failure['message']) }}</li>
                    @endforeach
                </ul>
                @foreach ($importResult?->notes ?? [] as $note)
                    <p>{{ $note }}</p>
                @endforeach
            </x-global::feedback.alert>
            @include('connector::partials.importSkipped')

            <div class="lt-form-actions">
                <x-global::forms.button tag="a" link="{{ BASE_URL }}/connector/show" contentRole="tertiary">{{ __('links.back_to_integrations') }}</x-global::forms.button>
                <x-global::forms.button tag="a" :link="$provider->stepUrl('connect')" contentRole="secondary">{{ __('links.integration_import_again') }}</x-global::forms.button>
            </div>
        @endif
    </x-global::layout.content-box>
</div>

@endsection
