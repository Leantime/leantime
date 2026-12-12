{{--
    The check step's state, sent again with every form on it: the column matching, the choices
    made (with "Skip for now" marks), the questions answered so far and the answers given on the
    question still open. $except leaves out the
    names a form sets itself.
--}}
@php
    $except = $except ?? [];
@endphp
@foreach (($matchParams ?? []) as $name => $value)
    @continue(in_array($name, $except, true))
    <input type="hidden" name="{{ $name }}" value="{{ $value }}" />
@endforeach
@foreach (($fixChoices['applied'] ?? []) as $fix)
    @continue(in_array('fixes', $except, true))
    <input type="hidden" name="fixes[{{ $fix['key'] }}][column]" value="{{ $fix['column'] }}" />
    <input type="hidden" name="fixes[{{ $fix['key'] }}][from]" value="{{ $fix['from'] }}" />
    <input type="hidden" name="fixes[{{ $fix['key'] }}][to]" value="{{ $fix['to'] }}" />
    @if (! empty($fix['skipped']))
        <input type="hidden" name="fixes[{{ $fix['key'] }}][skipped]" value="1" />
    @endif
@endforeach
@foreach (($asked ?? []) as $kind => $keys)
    <input type="hidden" name="asked[{{ $kind }}]" value="{{ implode(',', $keys) }}" />
@endforeach
@foreach (($answering ?? []) as $kind => $keys)
    <input type="hidden" name="answering[{{ $kind }}]" value="{{ implode(',', $keys) }}" />
@endforeach
