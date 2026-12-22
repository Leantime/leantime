{{--
    Shown at /install instead of the form when Leantime can't use its database.

    Anyone can open this page, so it never shows the host, user, database name, a path or the
    error itself. Expects $problem, one of the kinds in DatabaseCheck.
--}}
@extends($layout)

@section('content')

<x-global::layout.page-header>
    {{ __('headlines.database_problem') }}
</x-global::layout.page-header>
<div class="regcontent" id="login">
    {!! $tpl->displayInlineNotification() !!}
    <p>{{ __('text.database_problem_'.$problem) }}</p><br />
    <p>{{ __('text.database_problem_log') }}</p>
    @dispatchFilter('problemHelp', '', ['problem' => 'database-connection'])
    <br />
    <p><x-global::forms.button tag="a" :link="BASE_URL.'/install'" contentRole="primary" style="width:100%;">{{ __('buttons.try_again') }}</x-global::forms.button></p>
</div>

@endsection
