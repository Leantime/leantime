{{--
    What went wrong, under a plugin's sentence. Always there, so a script can fill it.

    $errorId  Its id, for the key box's aria-describedby.
    $problem  PluginProblem or null.
--}}
<div id="{{ $errorId }}" class="plugin-error" role="alert" data-plugin-error @if (! empty($problem)) data-problem="{{ $problem->problem }}" @endif>@if (! empty($problem))<span>{{ $problem->message }}</span>
    @if ($problem->helpUrl)
        <a href="{{ $problem->helpUrl }}" target="_blank" rel="noopener noreferrer">{{ __('links.plugin_problem_help') }}</a>
    @elseif ($problem->help !== '')
        @dispatchFilter('problemHelp', '', ['problem' => $problem->help])
    @endif
@endif</div>
