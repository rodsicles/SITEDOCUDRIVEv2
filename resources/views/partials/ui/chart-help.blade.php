{{-- Small "?" button that opens a short description of a chart (resources/js/chart-help.js). Usage: @include('partials.ui.chart-help', ['key' => 'terms']) --}}
@php [$helpTitle, $helpText] = \App\Support\ChartHelp::get($key); @endphp
<button type="button" class="chart-help" data-chart-help data-help-title="{{ $helpTitle }}" data-help-text="{{ json_encode($helpText) }}" aria-label="About this chart: {{ $helpTitle }}" aria-haspopup="dialog" title="About this chart">?</button>
