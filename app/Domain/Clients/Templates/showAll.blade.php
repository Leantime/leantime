@extends($layout)
@section('content')

<x-global::layout.page-header icon="fa fa-address-book" :eyebrow="__('label.administration')">
    {!! __('headline.all_clients') !!}
</x-global::layout.page-header>

<div class="maincontent">
    <x-global::layout.content-box>

        {!! $tpl->displayNotification() !!}

        @can('clients.create')
             <x-global::forms.button tag="a" link="{{ BASE_URL }}/clients/newClient" contentRole="primary"><i class='fa fa-plus'></i> {!! __('link.new_client') !!}</x-global::forms.button>
        @endcan

        <table class="table table-bordered" cellpadding="0" cellspacing="0" border="0" id="allClientsTable">
            <colgroup>
                <col class='con0' />
                <col class='con1' />
                <col class='con0' />
            </colgroup>
            <thead>
                <tr>
                    <th class='head0'>{!! __('label.client_id') !!}</th>
                    <th class='head1'>{!! __('label.client_name') !!}</th>
                    <th class='head0'>{!! __('label.url') !!}</th>
                    <th class='head1'>{!! __('label.number_of_projects') !!}</th>
                </tr>
            </thead>
            <tbody>

            @foreach ($allClients as $row)
                <tr>
                    <td>{{ $row['id'] }}</td>
                    <td>
                        <a class="" href="{{ BASE_URL }}/clients/showClient/{{ $row['id'] }}"><i class='fa fa-plus'></i> {{ $row['name'] }}</a>
                    </td>
                    <td>
                        @if ($website = \Leantime\Domain\Clients\Services\Clients::websiteLink($row['internet']))
                            <a href="{{ $website }}" target="_blank">{{ $row['internet'] }}</a>
                        @else
                            {{ $row['internet'] }}
                        @endif
                    </td>
                    <td>{{ $row['numberOfProjects'] }}</td>
                </tr>
            @endforeach

            </tbody>
        </table>

    </x-global::layout.content-box>
</div>

@once
@push('scripts')
<script type="text/javascript">

    @dispatchEvent('scripts.afterOpen')

    jQuery(document).ready(function() {

        leantime.clientsController.initClientTable();


    });

    @dispatchEvent('scripts.beforeClose')

</script>
@endpush
@endonce

@endsection
