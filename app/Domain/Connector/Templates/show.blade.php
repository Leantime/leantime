@extends($layout)

@section('content')

<x-global::layout.page-header icon="fa-solid fa-right-left">
    {{ __('headlines.integrations') }}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::navigation.view-tabs :label="__('headlines.integrations')" :tabs="[
        ['url' => BASE_URL.'/connector/show', 'label' => __('tabs.connector_import'), 'active' => $tab === 'import'],
        ['url' => BASE_URL.'/connector/show?tab=export', 'label' => __('tabs.connector_export'), 'active' => $tab === 'export'],
    ]" />

    <x-global::layout.content-box>
        {!! $tpl->displayNotification() !!}

        <div class="lt-ways">
            @include($tab === 'export' ? 'connector::partials.export' : 'connector::partials.import')
        </div>
    </x-global::layout.content-box>
</div>

@endsection
