
<h1>{{ __('popover.latest_plugins') }}</h1>
<p>{{ __('text.extend_leantime_latest_plugins') }}<br /><a href="{{ BASE_URL }}/plugins/marketplace"><i class="fa-solid fa-store"></i> {{ __('links.plugin_store') }}</a></p><br />

<br />
<div>
    <ul>

@foreach($plugins as $plugin)

    <li onclick="window.location='#/plugins/details/{{ $plugin->identifier }}'">
        <div class="tw-float-left tw-mr-m">@include('plugins::partials.picture', ['size' => 75])</div>
            @if (! empty($plugin->name))
            <a href="#/plugins/details/{{ $plugin->identifier }}"> <strong>{!! $plugin->name !!}</strong> {{ $plugin->version ? "(v".$plugin->version.")" : "" }}</a><br />
                <x-global::inlineLinks :links="$plugin->getMetadataLinks()" />
            @endif

            @if (! empty($desc = $plugin->getCardDesc()))
                <p>{!! $desc !!}</p>
            @endif
        <div class="clearall"></div>
        <hr />
    </li>

@endforeach
    </ul>
