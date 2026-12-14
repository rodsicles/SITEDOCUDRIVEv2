{{--
  Submission compliance analytics (ComplianceAnalyticsService::report). Not a ranking:
  people are alphabetical, programs in catalog order, no scores or ranks per person.
  Expects: $compliance, $analyticsRoute.
--}}
@php
    $c = $compliance;
    $f = $c['filters'];
    $viewer = auth()->user();
    $isFaculty = $viewer->isFaculty();
    $canRemind = $viewer->hasOversightAccess() || $viewer->isProgramCoordinator();
    $statusLabels = \App\Services\ComplianceAnalyticsService::STATUSES;
    $route = $analyticsRoute ?? 'dean.analytics';
    $keep = array_filter([
        'school_year' => $f['school_year'], 'semester' => $f['semester'], 'program' => $f['program'],
        'term' => $f['term'], 'item' => $f['item'], 'status' => $f['status'] !== 'all' ? $f['status'] : null, 'q' => $f['q'],
    ], fn ($v) => $v !== null && $v !== '');
    $link = fn (array $over) => route($route, array_filter(array_merge($keep, $over), fn ($v) => $v !== null && $v !== '' && $v !== 'all')).'#compliance-list';
    $programOptions = $viewer->isDeanOrSecretary()
        ? \App\Models\Program::labels()
        : collect(\App\Support\CoordinatorDepartment::programs($viewer))->mapWithKeys(fn ($code) => [$code => $code])->all();
    $t = $c['totals'];
    $h = $c['headline'];
    $chartStatus = fn (array $groups) => [
        'labels' => array_column($groups, 'label'),
        'keys' => array_map(fn ($g) => ['term' => $g['term'], 'item' => $g['item']], $groups),
        'series' => collect($statusLabels)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'values' => array_column($groups, $key)])->values()->all(),
    ];
    $requests = $c['requests'];
    $statusCharts = [
        ['id' => 'complianceTerms', 'title' => 'TOS & TOQ by term', 'help' => 'terms', 'groups' => $c['byTerm'], 'wide' => true, 'payload' => $chartStatus($c['byTerm'])],
        ['id' => 'complianceGuides', 'title' => 'Teaching Guides & Lab Manuals', 'help' => 'guides', 'groups' => $c['byGuide'], 'wide' => false, 'payload' => $chartStatus($c['byGuide'])],
    ];
    $chartLink = $link(['term' => '__TERM__', 'item' => '__ITEM__', 'status' => '__STATUS__']);
    $overallPayload = ['labels' => array_values($statusLabels), 'keys' => array_keys($statusLabels), 'values' => array_map(fn ($k) => $t[$k], array_keys($statusLabels))];
    $programPayload = [
        'labels' => array_column($c['byProgram'], 'program'),
        'series' => collect($statusLabels)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'values' => array_map(fn ($p) => $p['shares'][$key], $c['byProgram'])])->values()->all(),
        'target' => \App\Services\ComplianceAnalyticsService::TARGET_RATE,
    ];
    $timingPayload = $c['timing'];
    $agingPayload = $c['aging'];
    $trendPayload = $c['yearTrend'];
    $progressPayload = $c['progress'];
    $heat = $c['heatmap'];
    $target = \App\Services\ComplianceAnalyticsService::TARGET_RATE;
    // ▲/▼ vs the previous term; colour follows whether the change is good (late and missing should go down).
    $delta = function (?float $change, bool $upIsGood = true) use ($h) {
        if ($change === null) {
            return null;
        }
        $good = $change == 0 ? null : (($change > 0) === $upIsGood);

        return ['text' => ($change > 0 ? '▲ ' : ($change < 0 ? '▼ ' : '')).abs($change).' pts', 'class' => $good === null ? '' : ($good ? 'is-up' : 'is-down'), 'vs' => $h['previousLabel']];
    };
    $kpis = [
        ['label' => 'Completion', 'value' => $t['rate'], 'hint' => number_format($t['submitted']).' of '.number_format($t['required']).' required files', 'delta' => $delta($h['changes']['rate'] ?? null)],
        ['label' => 'On time', 'value' => $t['onTimeRate'], 'hint' => number_format($t['on_time']).' of '.number_format($t['submitted']).' submitted', 'delta' => $delta($h['changes']['onTimeRate'] ?? null)],
        ['label' => 'Late', 'value' => $t['lateRate'], 'hint' => number_format($t['late']).' of '.number_format($t['submitted']).' submitted', 'delta' => $delta($h['changes']['lateRate'] ?? null, false)],
        ['label' => 'Missing', 'value' => $t['missingRate'], 'hint' => number_format($t['not_submitted']).' overdue · '.number_format($t['not_yet_due']).' not yet due', 'delta' => $delta($h['changes']['missingRate'] ?? null, false)],
    ];
    $requestPayload = [
        'labels' => array_keys($requests['categories']),
        'series' => collect($requests['statuses'])->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'values' => array_column(array_values($requests['categories']), $key)])->values()->all(),
    ];
@endphp

<section id="compliance" class="analytics-section content-card mb-0 compliance" aria-labelledby="compliance-heading" data-compliance-analytics>
    <div class="card-header flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 id="compliance-heading" class="card-title">{{ $isFaculty ? 'My submissions' : 'Submission compliance' }}</h3>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ $c['termLabel'] }} · TOS, TOQ, Teaching Guides, Lab Manuals and document requests</p>
        </div>
        <span class="compliance__fresh" title="Figures are refreshed every 10 minutes">Updated {{ $c['generatedAt']->diffForHumans() }}</span>
    </div>

    <div class="compliance-top">
    <form method="GET" action="{{ route($route) }}#compliance" class="compliance-filters" aria-label="Compliance filters">
        <label class="compliance-filters__field">
            <span>School year</span>
            <select name="school_year" class="form-control">
                @foreach(($schoolYearOptions ?? []) as $value => $label)
                    <option value="{{ $value }}" @selected((string) $f['school_year'] === (string) $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="compliance-filters__field">
            <span>Semester</span>
            <select name="semester" class="form-control">
                <option value="1st" @selected($f['semester'] === '1st')>1st Semester</option>
                <option value="2nd" @selected($f['semester'] === '2nd')>2nd Semester</option>
            </select>
        </label>
        @if(!$isFaculty && count($programOptions) > 1)
        <label class="compliance-filters__field">
            <span>Program</span>
            <select name="program" class="form-control">
                <option value="">All {{ $viewer->isDeanOrSecretary() ? 'programs' : 'my programs' }}</option>
                @foreach($programOptions as $code => $label)
                    <option value="{{ $code }}" @selected($f['program'] === $code)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @endif
        <div class="compliance-filters__actions">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <a href="{{ route($route) }}#compliance" class="btn btn-secondary btn-sm">Reset</a>
        </div>
    </form>
    @if(!$isFaculty && !empty($c['names']))
    @php
        $names = $c['names'];
        $sections = \App\Services\ComplianceAnalyticsService::NAME_SECTIONS;
    @endphp
    <aside class="compliance-names" data-compliance-names aria-labelledby="compliance-names-heading">
        <div class="compliance-names__head">
            <h4 id="compliance-names-heading">Who submitted · S.Y. {{ $f['school_year'] }}–{{ $f['school_year'] + 1 }}</h4>
            <a href="#compliance-list" class="compliance-names__all" data-names-full>See full list</a>
        </div>
        <div class="compliance-names__switch" role="group" aria-label="Semester">
            @foreach(['1st' => '1st Sem', '2nd' => '2nd Sem'] as $sem => $label)
                <button type="button" data-names-semester="{{ $sem }}" aria-pressed="{{ $names['defaultSemester'] === $sem ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        <div class="compliance-names__switch compliance-names__switch--terms" role="group" aria-label="Term or file">
            @foreach($sections as $key => $label)
                <button type="button" data-names-section="{{ $key }}" aria-pressed="{{ $names['defaultSection'] === $key ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </div>
        @foreach($names['semesters'] as $sem => $bySection)
            @foreach($bySection as $section => $cols)
            <div class="compliance-names__pane" data-names-pane="{{ $sem }}|{{ $section }}" @if($sem !== $names['defaultSemester'] || $section !== $names['defaultSection']) hidden @endif>
                <p class="sr-only">{{ $sem }} Semester, {{ $sections[$section] }}</p>
                @if(!empty($cols['due']))
                <p class="compliance-names__due">Due {{ $cols['due']['label'] }}
                    @if($cols['due']['state'] === 'near')<span class="compliance-due compliance-due--near">Near due date</span>@elseif($cols['due']['state'] === 'past')<span class="compliance-due compliance-due--past">Past due date</span>@endif
                </p>
                @endif
                @if($cols['submitted'] === [] && $cols['missing'] === [])
                    <p class="compliance-chart__empty">No faculty in scope for this semester.</p>
                @else
                <div class="compliance-names__cols">
                    @foreach(['submitted' => 'Submitted', 'missing' => 'Not submitted'] as $col => $heading)
                    <div class="compliance-names__col compliance-names__col--{{ $col }}">
                        <h5 data-col-heading="{{ $heading }}" data-col-count="{{ count($cols[$col]) }}">{{ $heading }} ({{ count($cols[$col]) }})</h5>
                        <ul>
                            @forelse($cols[$col] as $p)
                            <li>
                                <button type="button" class="compliance-names__person" data-names-person="{{ $sem }}|{{ $section }}|{{ $p['user_id'] }}" aria-haspopup="dialog">
                                    <span class="compliance-names__name">{{ $p['name'] }}</span>
                                    <span class="compliance-names__meta">{{ $p['program'] }}@if($p['assigned'] ?? false) · no load · using assigned courses @elseif($p['noLoad']) · no load on file @endif
                                        @if(($p['dueState'] ?? null) === 'near')<span class="compliance-due compliance-due--near">Near due date</span>@elseif(($p['dueState'] ?? null) === 'past')<span class="compliance-due compliance-due--past">Past due date</span>@endif
                                    </span>
                                    <span class="compliance-names__chips">
                                        @if($p['missing'] === [])
                                            @foreach($p['done'] as $d)<span class="compliance-chip compliance-chip--done">{{ $d }} ✓</span>@endforeach
                                        @else
                                            @foreach($p['missingTags'] ?? [] as $tag)<span class="compliance-chip {{ $tag['notYetDue'] ? 'compliance-chip--pending' : 'compliance-chip--missing' }}">@if($tag['course']){{ $tag['course'] }} · @endif{{ $tag['notYetDue'] ? $tag['item'].' not yet due' : 'missing '.$tag['item'] }}</span>@endforeach
                                        @endif
                                        @if($p['late'])<span class="compliance-chip compliance-chip--late">Late</span>@endif
                                    </span>
                                </button>
                            </li>
                            @empty
                            <li class="compliance-names__none">None</li>
                            @endforelse
                        </ul>
                    </div>
                    @endforeach
                </div>
                @endif
            </div>
            @endforeach
        @endforeach
        <details class="compliance-note compliance-note--fold">
            <summary>A–Z, not a ranking · click a name to see each subject</summary>
            Without a finalized Teacher's Load, the profile's assigned courses are checked (“using assigned courses”); with none, any upload counts (“no load on file”). “Near due date” = due within {{ \App\Services\ComplianceAnalyticsService::NEAR_DUE_DAYS }} days with files still missing.
        </details>
        @php
            $personData = [];
            foreach ($names['semesters'] as $sem => $bySection) {
                foreach ($bySection as $section => $cols) {
                    foreach (array_merge($cols['submitted'], $cols['missing']) as $p) {
                        $personData[$sem.'|'.$section.'|'.$p['user_id']] = [
                            'name' => $p['name'], 'program' => $p['program'], 'noLoad' => $p['noLoad'], 'assigned' => $p['assigned'] ?? false,
                            'dueState' => $p['dueState'] ?? null, 'subjects' => $p['subjects'] ?? [],
                            'context' => $sem.' Semester · '.$sections[$section],
                        ];
                    }
                }
            }
        @endphp
        <script type="application/json" data-names-data>@json($personData)</script>
    </aside>
    <dialog class="ui-dialog compliance-person-dialog" data-names-person-dialog aria-labelledby="compliance-person-title">
        <header class="ui-dialog__head">
            <div>
                <h2 id="compliance-person-title" class="ui-dialog__title" data-person-title></h2>
                <p class="ui-dialog__subtitle" data-person-subtitle></p>
            </div>
            <button type="button" class="ui-dialog__close" data-dialog-close aria-label="Close">&times;</button>
        </header>
        <div class="ui-dialog__body" data-person-body></div>
    </dialog>
    <dialog class="ui-dialog compliance-full-dialog" data-names-full-dialog aria-labelledby="compliance-full-title">
        <header class="ui-dialog__head">
            <div>
                <h2 id="compliance-full-title" class="ui-dialog__title">Who submitted · S.Y. {{ $f['school_year'] }}–{{ $f['school_year'] + 1 }}</h2>
                <p class="ui-dialog__subtitle">A–Z, not a ranking. Click a name to see each subject.</p>
            </div>
            <button type="button" class="ui-dialog__close" data-dialog-close aria-label="Close">&times;</button>
        </header>
        <div class="compliance-full__search">
            <label class="sr-only" for="compliance-full-search">Search names or subjects</label>
            <input id="compliance-full-search" type="search" class="form-control" placeholder="Search name, program or subject code (e.g. ITE115)" autocomplete="off" data-full-search>
        </div>
        <div class="ui-dialog__body" data-full-body></div>
    </dialog>
    @endif
    </div>

    @if($t['required'] === 0)
        {{-- No finalized loads for these filters: the names panel above still lists everyone; Faculty get a one-line note. --}}
        @if($isFaculty)
        <p class="compliance-chart__empty px-4">You have no finalized teaching load for this semester, so no TG, LB, TOS or TOQ files are expected yet.</p>
        @endif
    @else
    {{-- Headline rates, each with the change vs the previous term --}}
    <div class="compliance-kpis compliance-kpis--rates">
        @foreach($kpis as $k)
        <div class="analytics-metric">
            <div class="analytics-metric__label">{{ $k['label'] }}</div>
            <div class="analytics-metric__value">{{ $k['value'] === null ? '—' : $k['value'].'%' }}</div>
            <div class="analytics-metric__hint">{{ $k['hint'] }}</div>
            @if($k['delta'])<div class="compliance-delta-line"><span class="compliance-delta {{ $k['delta']['class'] }}">{{ $k['delta']['text'] }}</span> vs {{ $k['delta']['vs'] }}</div>@endif
        </div>
        @endforeach
        <div class="analytics-metric">
            @if($isFaculty)
            <div class="analytics-metric__label">Open document requests</div>
            <div class="analytics-metric__value">{{ number_format($requests['open']) }}</div>
            <div class="analytics-metric__hint">{{ number_format($requests['sent']) }} sent this school year</div>
            @else
            <div class="analytics-metric__label">Faculty with loads</div>
            <div class="analytics-metric__value">{{ number_format($t['faculty']) }}</div>
            <div class="analytics-metric__hint">{{ number_format($requests['open']) }} open document requests</div>
            @endif
        </div>
    </div>

    {{-- Charts --}}
    <div class="compliance-charts">
        @foreach($statusCharts as $chart)
        <figure class="compliance-chart {{ $chart['wide'] ? 'compliance-chart--wide' : '' }}">
            <figcaption>{{ $chart['title'] }} @include('partials.ui.chart-help', ['key' => $chart['help']])</figcaption>
            <div class="compliance-chart__canvas"><canvas id="{{ $chart['id'] }}" data-compliance-chart="status" data-chart="{{ json_encode($chart['payload']) }}" data-link="{{ $chartLink }}" role="img" aria-label="{{ $chart['title'] }}: stacked counts by status"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table">
                    <thead><tr><th scope="col">File</th>@foreach($statusLabels as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Required</th></tr></thead>
                    <tbody>
                    @foreach($chart['groups'] as $g)
                        <tr><th scope="row">{{ $g['label'] }}</th>@foreach(array_keys($statusLabels) as $key)<td>{{ $g[$key] }}</td>@endforeach<td>{{ $g['total'] }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </details>
        </figure>
        @endforeach

        <figure class="compliance-chart">
            <figcaption>Overall status @include('partials.ui.chart-help', ['key' => 'overall'])</figcaption>
            <div class="compliance-chart__canvas"><canvas id="complianceOverall" data-compliance-chart="donut" data-chart="{{ json_encode($overallPayload) }}" role="img" aria-label="Overall status of required files"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><tbody>
                    @foreach($statusLabels as $key => $label)<tr><th scope="row">{{ $label }}</th><td>{{ $t[$key] }}</td></tr>@endforeach
                </tbody></table>
            </details>
        </figure>

        @if(!$isFaculty && count($c['byProgram']) > 0)
        <figure class="compliance-chart compliance-chart--wide">
            <figcaption>Program comparison @include('partials.ui.chart-help', ['key' => 'program']) <span class="compliance-chart__sub">Share of required files · dashed line = {{ $target }}% target</span></figcaption>
            <div class="compliance-chart__canvas" style="height: {{ count($c['byProgram']) * 44 + 72 }}px"><canvas id="complianceProgram" data-compliance-chart="program" data-chart="{{ json_encode($programPayload) }}" role="img" aria-label="Per program, share of required files on time, late, not yet due and missing, with the {{ $target }} percent target"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><thead><tr><th scope="col">Program</th><th scope="col">Completion</th><th scope="col">Gap to {{ $target }}%</th>@foreach($statusLabels as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Required</th></tr></thead><tbody>
                    @foreach($c['byProgram'] as $p)<tr><th scope="row">{{ $p['program'] }}</th><td>{{ $p['rate'] }}%</td><td class="{{ $p['gap'] >= 0 ? 'compliance-gap is-met' : 'compliance-gap' }}">{{ $p['gap'] >= 0 ? 'Met' : $p['gap'].' pts' }}</td>@foreach(array_keys($statusLabels) as $key)<td>{{ $p['shares'][$key] }}% <span class="compliance-muted">({{ $p['counts'][$key] }})</span></td>@endforeach<td>{{ $p['required'] }}</td></tr>@endforeach
                </tbody></table>
            </details>
        </figure>
        @endif

        <figure class="compliance-chart">
            <figcaption>This year vs last year @include('partials.ui.chart-help', ['key' => 'year']) <span class="compliance-chart__sub">Completion % per section, {{ $f['semester'] }} Semester</span></figcaption>
            @if(array_filter($trendPayload['current'], fn ($v) => $v !== null) !== [])
            <div class="compliance-chart__canvas compliance-chart__canvas--short"><canvas id="complianceYear" data-compliance-chart="year" data-chart="{{ json_encode($trendPayload + ['currentLabel' => 'S.Y. '.$f['school_year'].'–'.($f['school_year'] + 1)]) }}" role="img" aria-label="Completion percent for Prelims, Midterms, Finals and TG and LB, this school year against last school year"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><thead><tr><th scope="col">Section</th><th scope="col">S.Y. {{ $f['school_year'] }}–{{ $f['school_year'] + 1 }}</th><th scope="col">{{ $trendPayload['previousLabel'] ?? 'Last year' }}</th></tr></thead><tbody>
                    @foreach($trendPayload['labels'] as $i => $label)<tr><th scope="row">{{ $label }}</th><td>{{ $trendPayload['current'][$i] === null ? '—' : $trendPayload['current'][$i].'%' }}</td><td>{{ ($trendPayload['previous'][$i] ?? null) === null ? '—' : $trendPayload['previous'][$i].'%' }}</td></tr>@endforeach
                </tbody></table>
            </details>
            @if($trendPayload['previous'] === null)<p class="compliance-chart__note">No finalized loads last school year, so only this year is shown.</p>@endif
            @else
            <p class="compliance-chart__empty">No required files this term yet.</p>
            @endif
        </figure>

        @if(!$isFaculty)
        <figure class="compliance-chart">
            <figcaption>Progress this semester @include('partials.ui.chart-help', ['key' => 'progress']) <span class="compliance-chart__sub">Completion % at the end of each day</span></figcaption>
            @if(count($progressPayload['values']) >= 2)
            <div class="compliance-chart__canvas compliance-chart__canvas--short"><canvas id="complianceProgress" data-compliance-chart="progress" data-chart="{{ json_encode($progressPayload) }}" role="img" aria-label="Daily completion percent this semester"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><tbody>@foreach($progressPayload['labels'] as $i => $label)<tr><th scope="row">{{ $label }}</th><td>{{ $progressPayload['values'][$i] }}%</td></tr>@endforeach</tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">A snapshot is saved every night at 11:50 PM. The line appears after two days of snapshots.</p>
            @endif
        </figure>
        @endif

        <figure class="compliance-chart">
            <figcaption>When files arrive @include('partials.ui.chart-help', ['key' => 'timing']) <span class="compliance-chart__sub">% of submitted files, by days before or after the deadline</span></figcaption>
            @if($c['timing']['total'] > 0)
            <div class="compliance-chart__canvas compliance-chart__canvas--short"><canvas id="complianceTiming" data-compliance-chart="timing" data-chart="{{ json_encode($timingPayload) }}" role="img" aria-label="Share of submitted files by how early or late they arrived"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><tbody>
                    @foreach($c['timing']['labels'] as $i => $label)<tr><th scope="row">{{ $label }}</th><td>{{ $c['timing']['shares'][$i] }}%</td><td>{{ $c['timing']['values'][$i] }} files</td></tr>@endforeach
                </tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">Set deadlines on the Submission Board to see how early files arrive.</p>
            @endif
        </figure>

        <figure class="compliance-chart">
            <figcaption>How long overdue @include('partials.ui.chart-help', ['key' => 'aging']) <span class="compliance-chart__sub">% of missing files, by days past the deadline</span></figcaption>
            @if($c['aging']['total'] > 0)
            <div class="compliance-chart__canvas compliance-chart__canvas--short"><canvas id="complianceAging" data-compliance-chart="aging" data-chart="{{ json_encode($agingPayload) }}" role="img" aria-label="Share of overdue files by days past the deadline"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><tbody>
                    @foreach($c['aging']['labels'] as $i => $label)<tr><th scope="row">{{ $label }}</th><td>{{ $c['aging']['shares'][$i] }}%</td><td>{{ $c['aging']['values'][$i] }} files</td></tr>@endforeach
                </tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">Nothing overdue{{ $c['aging']['noDeadline'] ? ' with a deadline set' : '' }}.</p>
            @endif
        </figure>

        @if($heat['rows'] !== [])
        <figure class="compliance-chart compliance-chart--wide">
            <figcaption>Completion by subject @include('partials.ui.chart-help', ['key' => 'heatmap']) <span class="compliance-chart__sub">% of required files submitted · darker = more complete</span></figcaption>
            <div class="compliance-heat__wrap">
            <table class="compliance-heat">
                <thead>
                    <tr><th scope="col" rowspan="2" class="compliance-heat__course">Subject</th>@foreach($heat['groups'] as $group => $span)<th scope="colgroup" colspan="{{ $span }}">{{ $group }}</th>@endforeach</tr>
                    <tr>@foreach($heat['columns'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr>
                </thead>
                <tbody>
                @foreach($heat['rows'] as $row)
                    <tr>
                        <th scope="row" class="compliance-heat__course"><b>{{ $row['course'] }}</b>@if($row['title'])<span>{{ $row['title'] }}</span>@endif</th>
                        @foreach($row['cells'] as $cell)
                            @if($cell === null)
                                <td class="is-na"><span class="sr-only">Not required</span></td>
                            @elseif($cell['notDue'])
                                <td class="is-notdue" title="Not yet due · 0 of {{ $cell['required'] }}">Not due</td>
                            @else
                                <td class="{{ $cell['rate'] === 0 ? 'is-zero' : '' }}" style="--heat: {{ (int) round($cell['rate'] * 0.5) }}%" title="{{ $cell['submitted'] }} of {{ $cell['required'] }} submitted">{{ $cell['rate'] }}%</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            <p class="compliance-chart__note">Blank = not required for that subject (LB only for subjects with lab units).</p>
        </figure>
        @endif
    </div>
    @endif

    {{-- Other categories: document requests --}}
    <div class="compliance-block">
        <h4>Document requests by category</h4>
        <div class="compliance-flow" aria-label="Request flow">
            <span><b>{{ number_format($requests['sent']) }}</b> requested</span>
            <i class="fas fa-arrow-right" aria-hidden="true"></i>
            <span><b>{{ number_format($requests['submitted']) }}</b> submitted</span>
            <i class="fas fa-arrow-right" aria-hidden="true"></i>
            <span><b>{{ number_format($requests['approved']) }}</b> approved</span>
            <span class="compliance-flow__note">Average time to submit: {{ $requests['avgSubmitHours'] !== null ? ($requests['avgSubmitHours'] >= 48 ? round($requests['avgSubmitHours'] / 24, 1).' days' : $requests['avgSubmitHours'].' hours') : '—' }}</span>
        </div>
        @if($requests['categories'] !== [])
        <figure class="compliance-chart compliance-chart--wide">
            <figcaption>Recipients by category and status @include('partials.ui.chart-help', ['key' => 'requests'])</figcaption>
            <div class="compliance-chart__canvas"><canvas id="complianceRequests" data-compliance-chart="requests" data-chart="{{ json_encode($requestPayload) }}" role="img" aria-label="Document request recipients by category and status"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table">
                    <thead><tr><th scope="col">Category</th>@foreach($requests['statuses'] as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
                    <tbody>@foreach($requests['categories'] as $name => $counts)<tr><th scope="row">{{ $name }}</th>@foreach(array_keys($requests['statuses']) as $key)<td>{{ $counts[$key] }}</td>@endforeach</tr>@endforeach</tbody>
                </table>
            </details>
        </figure>
        @else
        <p class="compliance-chart__empty">No document requests in this school year{{ $isFaculty ? ' were sent to you' : '' }}.</p>
        @endif
    </div>

    @if(!$isFaculty && $c['review'])
    <div class="compliance-block">
        <h4>Review speed (TG &amp; EQ files this term)</h4>
        <div class="compliance-kpis">
            <div class="analytics-metric"><div class="analytics-metric__label">Files uploaded</div><div class="analytics-metric__value">{{ number_format($c['review']['files']) }}</div><div class="analytics-metric__hint">{{ number_format($c['review']['reviewed']) }} opened by a reviewer</div></div>
            <div class="analytics-metric"><div class="analytics-metric__label">Time to first review</div><div class="analytics-metric__value">{{ $c['review']['avgFirstReviewHours'] === null ? '—' : ($c['review']['avgFirstReviewHours'] >= 48 ? round($c['review']['avgFirstReviewHours'] / 24, 1).' d' : $c['review']['avgFirstReviewHours'].' h') }}</div><div class="analytics-metric__hint">Average, upload to first reviewer view</div></div>
            <div class="analytics-metric"><div class="analytics-metric__label">Open revision notes</div><div class="analytics-metric__value">{{ number_format($c['review']['openNotes']) }}</div><div class="analytics-metric__hint">Not yet marked addressed</div></div>
            <div class="analytics-metric"><div class="analytics-metric__label">Files revised</div><div class="analytics-metric__value">{{ number_format($c['review']['revised']) }}</div><div class="analytics-metric__hint">Uploaded again after review</div></div>
        </div>
    </div>
    @endif

    @if($t['required'] > 0 && $isFaculty)
    {{-- Faculty: own checklist only --}}
    <div class="compliance-block" id="compliance-list">
        <h4>Your checklist</h4>
        <ul class="compliance-checklist">
            @foreach($c['checklist'] as $g)
            <li class="{{ $g['submitted'] === $g['required'] ? 'is-done' : '' }}">
                <span class="compliance-checklist__name">{{ $g['label'] }}</span>
                <span class="compliance-checklist__count">{{ $g['submitted'] }} of {{ $g['required'] }} courses</span>
                @if($g['due_at'])<span class="compliance-checklist__due">Due {{ $g['due_at']->format('M j, g:i A') }}</span>@endif
                @if($g['missing'] !== [])<span class="compliance-checklist__missing">Missing: {{ implode(', ', $g['missing']) }}</span>@endif
                @if($g['late'] !== [])<span class="compliance-checklist__late">Late: {{ implode(', ', $g['late']) }}</span>@endif
            </li>
            @endforeach
        </ul>
    </div>
    @elseif($t['required'] > 0)
    {{-- Who submitted / who did not (alphabetical, no ranking) --}}
    <div class="compliance-block" id="compliance-list">
        <div class="compliance-list__head">
            <h4>Who submitted</h4>
            <a href="{{ route('analytics.compliance.export', $keep) }}" class="btn btn-secondary btn-sm"><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
        </div>
        <nav class="compliance-seg" aria-label="Submission status filter">
            @foreach(\App\Services\ComplianceAnalyticsService::LIST_FILTERS as $key => $label)
                <a href="{{ $link(['status' => $key]) }}" class="{{ $f['status'] === $key ? 'is-active' : '' }}" @if($f['status'] === $key) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <form method="GET" action="{{ route($route) }}#compliance-list" class="compliance-filters compliance-filters--list">
            @foreach(array_diff_key($keep, array_flip(['term', 'item', 'q'])) as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <label class="compliance-filters__field"><span>Term</span>
                <select name="term" class="form-control"><option value="">All terms</option>@foreach(\App\Services\ComplianceAnalyticsService::TERMS as $key => $label)<option value="{{ $key }}" @selected($f['term'] === $key)>{{ $label }}</option>@endforeach</select>
            </label>
            <label class="compliance-filters__field"><span>File</span>
                <select name="item" class="form-control"><option value="">All files</option>@foreach(\App\Services\ComplianceAnalyticsService::ITEMS as $key => $label)<option value="{{ $key }}" @selected($f['item'] === $key)>{{ $label }}</option>@endforeach</select>
            </label>
            <label class="compliance-filters__field compliance-filters__field--grow"><span>Search</span>
                <input type="search" name="q" value="{{ $f['q'] }}" class="form-control" placeholder="Faculty name or course code">
            </label>
            <div class="compliance-filters__actions"><button type="submit" class="btn btn-primary btn-sm">Filter</button></div>
        </form>

        @if($c['people'] === [])
            <p class="compliance-chart__empty">No faculty match these filters.</p>
        @else
        <div class="overflow-x-auto">
        <table class="data-table compliance-people">
            <thead><tr><th scope="col">Faculty</th><th scope="col">Program</th><th scope="col">Submitted</th><th scope="col">Still missing</th><th scope="col">Late</th>@if($canRemind)<th scope="col"><span class="sr-only">Actions</span></th>@endif</tr></thead>
            <tbody>
            @foreach($c['people'] as $p)
                <tr>
                    <th scope="row">{{ $p['name'] }}</th>
                    <td>{{ $p['program'] }}</td>
                    <td><span class="compliance-count {{ $p['submitted'] === $p['required'] ? 'is-done' : '' }}">{{ $p['submitted'] }} of {{ $p['required'] }}</span></td>
                    <td>
                        @if($p['missing'] === [])<span class="compliance-chip compliance-chip--done">All submitted</span>
                        @else
                            @foreach(array_slice($p['missing'], 0, 4) as $m)<span class="compliance-chip compliance-chip--missing">{{ $m }}</span>@endforeach
                            @if(count($p['missing']) > 4)<details class="compliance-more"><summary>+{{ count($p['missing']) - 4 }} more</summary>@foreach(array_slice($p['missing'], 4) as $m)<span class="compliance-chip compliance-chip--missing">{{ $m }}</span>@endforeach</details>@endif
                        @endif
                    </td>
                    <td>@forelse($p['late'] as $l)<span class="compliance-chip compliance-chip--late">{{ $l }}</span>@empty — @endforelse</td>
                    @if($canRemind)
                    <td class="compliance-people__actions">
                        @if($p['missing'] !== [])
                        <form method="POST" action="{{ route('analytics.compliance.remind') }}">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $p['user_id'] }}">
                            @foreach(['school_year', 'semester', 'program', 'term', 'item'] as $name)@if(!empty($keep[$name]))<input type="hidden" name="{{ $name }}" value="{{ $keep[$name] }}">@endif @endforeach
                            <button type="submit" class="btn btn-secondary btn-sm" title="Send an in-app and email reminder listing the missing files">Remind</button>
                        </form>
                        @endif
                    </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <p class="compliance-note">Listed alphabetically. This is a status list, not a ranking.</p>
        @endif
    </div>
    @endif
</section>
