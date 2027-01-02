{{-- How to export from one tool: $tool from Presets::tools(), and its $slug for the guide's anchor. --}}
<ol class="lt-move-list">
    @foreach ($tool['steps'] as $step)
        <li>{{ $step }}</li>
    @endforeach
</ol>
@if ($tool['along'] !== '')
    <p class="lt-import-hint">{{ $tool['along'] }}</p>
@endif
<p><a href="{{ \Leantime\Domain\CsvImport\Services\CsvImport::DOCS_URL }}#from-{{ $slug }}" target="_blank" rel="noopener">{{ sprintf(__('links.import_from_guide'), $tool['name']) }}</a></p>
