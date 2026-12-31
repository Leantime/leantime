@extends($layout)

@section('content')

    @include('plugins::partials.pluginheader')

    @displayNotification()

    <div class="maincontent">

        @include('plugins::partials.plugintabs',  ["currentUrl" => "marketplace"])

       <x-global::layout.content-box>

           @if ($pluginsReadOnly)
               <x-global::feedback.alert class="tw-mb-m">{{ __('text.plugins_read_only') }}</x-global::feedback.alert>
           @endif

           <div class="tw-w-full"
                hx-get="{{ BASE_URL }}/hx/plugins/marketplaceplugins/getlist"
                hx-trigger="load"
                hx-target="#pluginList"
                hx-indicator=".htmx-indicator, .htmx-loaded-content"
                hx-swap="outerHTML"
           >
               <div id="pluginList">
                   <div class="htmx-indicator tw-ml-m tw-mr-m tw-pt-l">
                       <x-global::loadingText type="plugincard" count="5" includeHeadline="false"/>
                   </div>
               </div>
           </div>

       </x-global::layout.content-box>

    </div>

@endsection
