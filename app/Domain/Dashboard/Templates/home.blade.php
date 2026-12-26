@extends($layout)

@section('content')

{{-- My Work has no visible header (the welcome widget greets instead); this one names the page
     for screen readers and the browser tab. --}}
<x-global::layout.page-header visuallyHidden>{{ __('popover.my_work') }}</x-global::layout.page-header>

<div class="maincontent" id="gridBoard" style="margin-top:0px; opacity:0;">

    {!! $tpl->displayNotification() !!}

    <div class="grid-stack">

        @foreach($dashboardGrid as $widget)

            @include('widgets::partials.widgetShell', ['widget' => $widget])

        @endforeach
    </div>
</div>

<script>

@dispatchEvent('scripts.afterOpen')

{{-- Right here, not on the page's ready event: that one waits for the text editor and the other
     large scripts, which nothing on this page needs before it shows. --}}
leantime.widgetController.initGrid();
leantime.widgetController.loadContent(['welcome', 'calendar', 'todos']);

@php(session(["usersettings.modals.homeDashboardTour" => 1]))
</script>

@endsection
