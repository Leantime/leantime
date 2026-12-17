{{--
    Project overview: things to do on this page (Dashboard\Services\ProjectStart). Each one ticks itself;
    the list goes away once all are done. Steps the person can't do here are left out.
--}}
@php
    $permitted = ['update' => 'comments.create', 'invite' => 'users.create'];
    $visible = array_values(array_filter($steps ?? [], fn ($s) => ! isset($permitted[$s['key']]) || \Illuminate\Support\Facades\Gate::allows($permitted[$s['key']])));
    $doneCount = count(array_filter($visible, fn ($s) => $s['done']));
@endphp
@if (count($visible) > 0 && $doneCount < count($visible))
    <section class="lt-project-start" aria-labelledby="lt-project-start-title">
        <h2 class="lt-project-start__title" id="lt-project-start-title">
            {{ __('dashboard.start.title') }}
            <span>{{ sprintf(__('help.guide.count_done'), $doneCount, count($visible)) }}</span>
        </h2>
        <ol class="lt-project-start__list">
            @foreach ($visible as $step)
                <li class="lt-project-start__step{{ $step['done'] ? ' is-done' : '' }}{{ $step['key'] === $next ? ' is-next' : '' }}">
                    <a href="{{ $step['href'] }}" @if ($step['onclick'] !== '') onclick="{{ $step['onclick'] }}" @endif>
                        <span class="lt-project-start__mark" aria-hidden="true">
                            @if ($step['done'])<i class="fa fa-check"></i>@endif
                        </span>
                        <span class="lt-project-start__label">{{ __($step['label']) }}</span>
                        @if ($step['done'])
                            <span class="sr-only">{{ __('help.guide.done') }}</span>
                        @else
                            <i class="fa fa-chevron-right lt-project-start__go" aria-hidden="true"></i>
                        @endif
                    </a>
                </li>
            @endforeach
        </ol>
    </section>
@endif
