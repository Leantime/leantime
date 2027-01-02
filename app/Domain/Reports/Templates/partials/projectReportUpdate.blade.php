{{-- What the period picker gets back: the new report body, and its own button with the new period. --}}
@include('reports::partials.projectReportBody', ['report' => $report, 'period' => $period, 'projectId' => $projectId])
@include('reports::partials.projectReportPeriod', ['period' => $period, 'oob' => true])
