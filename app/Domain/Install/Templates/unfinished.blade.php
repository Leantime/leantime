{{--
    Shown at /install when an earlier install stopped partway and a new one can't start.

    Anyone can open this page, so it never shows a path, a database name or an error, and it has
    no button that changes anything. Expects $state, UnfinishedInstall::STOPPED or ::HAS_DATA.
--}}
@extends($layout)

@section('content')

<x-global::layout.page-header>
    {{ __('headlines.unfinished_install_'.$state) }}
</x-global::layout.page-header>
<div class="regcontent" id="login">
    {!! $tpl->displayInlineNotification() !!}
    <p>{{ __('text.unfinished_install_'.$state) }}</p><br />
    <p>{{ __('text.unfinished_install_'.$state.'_next') }}</p>
    @dispatchFilter('problemHelp', '', ['problem' => $state === 'stopped' ? 'install-incomplete' : 'install-has-data'])
</div>

@endsection
