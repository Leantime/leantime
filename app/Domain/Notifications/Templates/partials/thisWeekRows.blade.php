{{-- Rows of the "Your week" panel (thisWeek.blade.php). A to-do has no icon; see there. --}}
<ul class="lt-coming-up-list">
    @foreach ($rows as $row)
        <li class="lt-coming-up-row" data-kind="{{ $row['kind'] }}">
            @isset($icons[$row['kind']])
                <span class="lt-coming-up-icon" aria-hidden="true"><i class="{{ $icons[$row['kind']] }}"></i></span>
            @endisset
            <a class="lt-coming-up-link" href="{{ $row['href'] }}">
                <span class="lt-coming-up-title">{{ $row['title'] }}</span>
                @if ($row['why'] !== '')
                    <span class="lt-coming-up-why">{{ $row['why'] }}</span>
                @endif
            </a>
        </li>
    @endforeach
</ul>
