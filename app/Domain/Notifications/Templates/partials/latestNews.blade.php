<h1>{{ __('headlines.latest_from_leantime') }}</h1>
<br />
<div>
    <ul>
        @if(is_string($rss))
            {{ $rss }}
        @else
            @foreach ($rss->channel->item as $item)
                <li style="border-bottom:1px solid var(--main-border-color)">
                    <strong><a href="{{ $item->link }}" target="_blank">{{ $item->title }}</a></strong><br/>
                    <small class="tw-pb-1">{{ $item->pubDate }}</small><br />
                    <p>{!! $item->description !!}</p>
                    <div class="clearall"></div>
                </li>
            @endforeach
        @endif
    </ul>
</div>
