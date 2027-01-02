{{-- Step 3 of the full import: what was in the file next to what is here now, and what is left to do. --}}
@php
    $counted = $done['counted'];
    $isComplete = array_filter($counted['rows'] ?? [], fn (array $row): bool => $row[1] < $row[0]) === [];
@endphp

@if ($counted === null)
    <x-global::feedback.alert tone="success" :title="__('headlines.import_everything_done')" />
@elseif ($isComplete)
    <x-global::feedback.alert tone="success" :title="__('headlines.import_everything_done')">{{ __('text.import_everything_proof') }}</x-global::feedback.alert>
@else
    <x-global::feedback.alert tone="warning" :title="__('headlines.import_everything_short')">{{ __('text.import_everything_short_by') }}</x-global::feedback.alert>
@endif

@if ($counted !== null)
    <table class="table lt-move-proof">
        <thead>
            <tr>
                <td></td>
                <th scope="col">{{ __('label.import_everything_in_file') }}</th>
                <th scope="col">{{ __('label.import_everything_here_now') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($counted['rows'] as $what => [$inFile, $here])
                <tr>
                    <td>{{ __('label.import_everything_'.$what) }}</td>
                    <td>{{ number_format($inFile) }}</td>
                    <td>
                        <i @class(['fa', 'fa-circle-check' => $here >= $inFile, 'fa-triangle-exclamation' => $here < $inFile]) aria-hidden="true"></i>
                        {{ number_format($here) }}
                        @if ($what === 'people' && $here > $inFile)
                            <small>{{ __('text.import_everything_plus_you') }}</small>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
@foreach ($done['notes'] as $note)
    <p>{{ $note }}</p>
@endforeach

<x-global::elements.section-header as="h2">{{ __('headlines.import_everything_todo') }}</x-global::elements.section-header>
<ul class="lt-list">
    @if ($counted === null || $counted['passwords'] + $counted['invitations'] > 0)
        <x-global::elements.list-item lead="tile" icon="fa fa-paper-plane" tone="accent" :title="__('label.import_everything_do_email')">
            {{ __('text.import_everything_do_email') }}
            <a href="https://docs.leantime.io/installation/email-configuration/" target="_blank" rel="noopener">{{ __('links.import_everything_email') }} <i class="fa fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
        </x-global::elements.list-item>
    @endif
    @if (($counted['passwords'] ?? 0) > 0)
        <x-global::elements.list-item lead="tile" icon="fa fa-key" tone="accent" :title="sprintf(__('label.import_everything_do_passwords'), $counted['passwords'])">
            {{ __('text.import_everything_do_passwords') }}
        </x-global::elements.list-item>
    @endif
    @if (($counted['invitations'] ?? 0) > 0)
        <x-global::elements.list-item lead="tile" icon="fa fa-envelope" tone="accent" :title="sprintf(__('label.import_everything_do_invites'), $counted['invitations'])">
            {{ __('text.import_everything_do_invites') }}
            <a href="{{ BASE_URL }}/users/showAll">{{ __('links.import_everything_people') }}</a>
        </x-global::elements.list-item>
    @endif
    <x-global::elements.list-item lead="tile" icon="fa fa-eye" tone="accent" :title="__('label.import_everything_do_look')">
        {{ __('text.import_everything_do_look') }}
        <a href="{{ BASE_URL }}/projects/showAll">{{ __('links.import_everything_projects') }}</a>
    </x-global::elements.list-item>
</ul>
{{-- At the start: the Guide button sits over the end of the page. --}}
<div class="lt-form-actions lt-form-actions--start">
    <x-global::forms.button tag="a" link="{{ BASE_URL }}/dashboard/home" contentRole="primary">{{ __('buttons.import_everything_open') }}</x-global::forms.button>
</div>
