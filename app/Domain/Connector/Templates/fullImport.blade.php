@extends($layout)

@section('content')

<x-global::layout.page-header icon="fa-solid fa-right-left">
    {{ __('headlines.integrations') }} / {{ __('headlines.import_everything') }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box :resizable="false" :rightWidth="340">
        {{-- A step past the last one marks all of them done. --}}
        <x-global::navigation.steps class="lt-import-steps" :current="$step === 3 ? 4 : $step" :label="__('label.import_progress')"
            :steps="[__('label.import_everything_step_file'), __('label.import_everything_step_check'), __('label.import_everything_step_done')]" />

        {!! $tpl->displayNotification() !!}

        @include('connector::partials.fullImport'.['File', 'Check', 'Done'][$step - 1])

        @if ($step === 1)
            <x-slot:right>
                <x-global::elements.section-header as="h3">{{ __('headlines.import_where_file') }}</x-global::elements.section-header>
                <ol class="lt-move-list">
                    <li>{{ __('text.import_everything_how_1') }}</li>
                    <li>{{ __('text.import_everything_how_2') }}</li>
                    <li>{{ __('text.import_everything_how_3') }}</li>
                </ol>
            </x-slot:right>
        @elseif ($step === 2)
            <x-slot:right>
                <x-global::elements.section-header as="h3">{{ __('headlines.import_everything_next') }}</x-global::elements.section-header>
                @foreach (['you' => 'owner', 'team' => 'passwords', 'invites' => 'invited'] as $who => $what)
                    <p><strong>{{ __('label.import_everything_'.$who) }}</strong><br />{{ __('text.import_everything_'.$what) }}</p>
                @endforeach
            </x-slot:right>
        @endif
    </x-global::layout.content-box>
</div>

@endsection
