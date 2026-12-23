@isset($action, $module)
    @include("$module::$action")
@else
    @yield('content')
@endisset
{{-- A dialog's own scripts run after its content, like the scripts of a full page. --}}
@stack('scripts')
