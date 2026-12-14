@php
    $eFilters = $engagementFilters ?? [];
    $isFaculty = auth()->user()->isFaculty();
    $isDeanOrSec = auth()->user()->isDeanOrSecretary();
    $weekly = ($weeklyTrend ?? collect())->values();
    $weeklyPayload = [
        'labels' => $weekly->pluck('week')->all(),
        'actions' => $weekly->pluck('actions')->all(),
        'users' => $weekly->pluck('active_users')->all(),
        'showUsers' => !$isFaculty,
    ];
    $ov = $engagementOverview ?? null;
    $k = $ov['kpis'] ?? null;
    // Breakdown: top 5 types, the rest folded into "Other".
    $breakdown = ($activityBreakdown ?? collect())->values();
    $breakdownTotal = max((int) $breakdown->sum('count'), 1);
    $top = $breakdown->take(5)->map(fn ($b) => ['label' => $b['type'], 'count' => $b['count']]);
    if ($breakdown->count() > 5) {
        $top->push(['label' => 'Other', 'count' => (int) $breakdown->slice(5)->sum('count')]);
    }
    $donutPayload = ['labels' => $top->pluck('label')->all(), 'values' => $top->pluck('count')->all()];
    $statusLabels = \App\Services\EngagementAnalyticsService::STATUSES;
    $people = $ov['people'] ?? [];
    $roleCounts = collect($people)->countBy('role');
    // Person dialog data (same scope as the table); rendered as JSON, read with textContent.
    $engageData = [
        'people' => collect($people)->keyBy('id')->map(fn ($p) => [
            'name' => $p['name'], 'role' => $p['role'], 'program' => $p['program'],
            'status' => $statusLabels[$p['status']], 'last' => $p['lastActiveLabel'], 'weekly' => $p['weekly'],
        ])->all(),
        'recent' => $ov['recent'] ?? [],
        'weeks' => $ov['weekLabels'] ?? [],
    ];
    $fmtChange = function (?float $change, string $unit = ' pts') {
        if ($change === null) {
            return null;
        }

        return ['text' => ($change > 0 ? '▲ ' : ($change < 0 ? '▼ ' : '')).abs($change).$unit, 'class' => $change > 0 ? 'is-up' : ($change < 0 ? 'is-down' : '')];
    };
@endphp

<section class="analytics-section content-card mb-0" aria-labelledby="engagement-heading">
    <div class="card-header flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 id="engagement-heading" class="card-title">Engagement and activity</h3>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">{{ $engagementScopeLabel ?? '' }}</p>
        </div>
        @if(!$isFaculty && $people !== [])
            <a href="{{ route('analytics.engagement.export', array_filter(['school_year' => $eFilters['school_year'] ?? null, 'program' => $eFilters['program'] ?? null])) }}" class="btn btn-secondary btn-sm" data-engage-export><i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV</a>
        @endif
    </div>

    @if($isFaculty)
    @php
        $my = $myEngagementStats ?? [];
        $avg = $departmentAvgStats ?? [];
        $metrics = [
            ['label' => 'Actions', 'key' => 'total_actions'],
            ['label' => 'Logins', 'key' => 'logins'],
            ['label' => 'Uploads', 'key' => 'uploads'],
            ['label' => 'Documents viewed', 'key' => 'document_views'],
            ['label' => 'Notifications read', 'key' => 'read_rate', 'suffix' => '%'],
        ];
    @endphp
    <div class="engage-kpis">
        @foreach($metrics as $m)
        @php $myVal = $my[$m['key']] ?? 0; $avgVal = $avg[$m['key']] ?? 0; $suffix = $m['suffix'] ?? ''; @endphp
        <div class="engage-kpi">
            <span class="engage-kpi__label">{{ $m['label'] }}</span>
            <b class="engage-kpi__value">{{ number_format($myVal) }}{{ $suffix }}</b>
            <span class="engage-kpi__hint">Program avg {{ number_format($avgVal) }}{{ $suffix }} · <span class="compliance-delta {{ $myVal >= $avgVal ? 'is-up' : 'is-down' }}">{{ $myVal >= $avgVal ? 'at or above' : 'below' }}</span></span>
        </div>
        @endforeach
    </div>
    <div class="engage-charts engage-charts--single">
        <figure class="engage-chart">
            <div class="engage-chart__head">
                <figcaption>{{ $isFaculty ? 'Your weekly activity' : 'Weekly activity' }} @include('partials.ui.help', ['key' => $isFaculty ? 'weeklyMine' : 'weekly'])<span class="compliance-chart__sub">Actions per week · dashed line = average</span></figcaption>
                @if($weekly->count() > 4)
                <div class="engage-seg" role="group" aria-label="Weeks shown">
                    <button type="button" data-engage-range="4" aria-pressed="false">4 wks</button>
                    @if($weekly->count() > 12)<button type="button" data-engage-range="12" aria-pressed="true">12 wks</button>@endif
                    <button type="button" data-engage-range="all" aria-pressed="{{ $weekly->count() > 12 ? 'false' : 'true' }}">S.Y.</button>
                </div>
                @endif
            </div>
            @if($weekly->isNotEmpty())
            <div class="engage-chart__canvas"><canvas data-engage-chart="weekly" data-chart="{{ json_encode($weeklyPayload) }}" data-range="{{ $weekly->count() > 12 ? '12' : 'all' }}" role="img" aria-label="Actions per week{{ $isFaculty ? '' : ' with active users in the tooltip' }}"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><thead><tr><th scope="col">Week of</th><th scope="col">Actions</th>@unless($isFaculty)<th scope="col">Active users</th>@endunless</tr></thead><tbody>
                    @foreach($weekly as $w)<tr><th scope="row">{{ $w['week'] }}</th><td>{{ $w['actions'] }}</td>@unless($isFaculty)<td>{{ $w['active_users'] }}</td>@endunless</tr>@endforeach
                </tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">No activity recorded for this school year yet.</p>
            @endif
        </figure>
    </div>

    @else
    @if($k)
    <div class="engage-kpis">
        @php
            $tiles = [
                ['label' => 'Active users', 'help' => 'activeUsers', 'value' => $k['active']['rate'].'%', 'hint' => $k['active']['count'].' of '.$k['total'].' active in the last 7 days', 'change' => $fmtChange($k['active']['change'])],
                ['label' => 'Actions', 'value' => number_format($k['actions']['count']), 'hint' => number_format($k['actions']['last7']).' in the last 7 days', 'change' => $fmtChange($k['actions']['change'], '%')],
                ['label' => 'Uploaded', 'help' => 'uploaded', 'panes' => $k['uploadedBy'] ?? ['sy' => $k['uploaded'] + ['label' => 'S.Y.']]],
                ['label' => 'Never uploaded', 'value' => $k['neverUploaded']['rate'].'%', 'hint' => $k['neverUploaded']['count'].' of '.$k['total'].' people', 'change' => null],
            ];
        @endphp
        @foreach($tiles as $tile)
        @if(isset($tile['panes']))
        @php
            // Default to the running semester of this school year, else the whole S.Y.
            $current = \App\Support\SchoolTerm::current();
            $pick = isset($tile['panes'][$current]) && ($tile['panes'][$current]['started'] ?? false) && ($k['uploaded']['change'] !== null) ? $current : 'sy';
        @endphp
        <div class="engage-kpi" data-engage-switch>
            <div class="engage-kpi__top">
                <span class="engage-kpi__label">{{ $tile['label'] }}@isset($tile['help']) @include('partials.ui.help', ['key' => $tile['help']])@endisset</span>
                <div class="engage-seg engage-seg--mini" role="group" aria-label="Uploaded: period">
                    @foreach($tile['panes'] as $key => $pane)<button type="button" data-engage-pick="{{ $key }}" aria-pressed="{{ $key === $pick ? 'true' : 'false' }}">{{ $key === 'sy' ? 'S.Y.' : $key }}</button>@endforeach
                </div>
            </div>
            @foreach($tile['panes'] as $key => $pane)
            @php $paneChange = $fmtChange($pane['change']); @endphp
            <div data-engage-pane="{{ $key }}" @if($key !== $pick) hidden @endif>
                <b class="engage-kpi__value">{{ $pane['rate'] }}%</b>
                <span class="engage-kpi__hint">{{ $pane['count'] }} of {{ $k['total'] }} people · {{ $key === 'sy' ? 'this S.Y.' : $pane['label'].'ester' }}@if(($pane['started'] ?? true) === false) · not started @endif @if($paneChange) · <span class="compliance-delta {{ $paneChange['class'] }}">{{ $paneChange['text'] }}</span> vs prior week @endif</span>
            </div>
            @endforeach
        </div>
        @continue
        @endif
        <div class="engage-kpi">
            <span class="engage-kpi__label">{{ $tile['label'] }}@isset($tile['help']) @include('partials.ui.help', ['key' => $tile['help']])@endisset</span>
            <b class="engage-kpi__value">{{ $tile['value'] }}</b>
            <span class="engage-kpi__hint">{{ $tile['hint'] }}@if($tile['change']) · <span class="compliance-delta {{ $tile['change']['class'] }}">{{ $tile['change']['text'] }}</span> vs prior week @endif</span>
        </div>
        @endforeach
    </div>
    @endif

    <div class="engage-charts">
        <figure class="engage-chart">
            <div class="engage-chart__head">
                <figcaption>{{ $isFaculty ? 'Your weekly activity' : 'Weekly activity' }} @include('partials.ui.help', ['key' => $isFaculty ? 'weeklyMine' : 'weekly'])<span class="compliance-chart__sub">Actions per week · dashed line = average</span></figcaption>
                @if($weekly->count() > 4)
                <div class="engage-seg" role="group" aria-label="Weeks shown">
                    <button type="button" data-engage-range="4" aria-pressed="false">4 wks</button>
                    @if($weekly->count() > 12)<button type="button" data-engage-range="12" aria-pressed="true">12 wks</button>@endif
                    <button type="button" data-engage-range="all" aria-pressed="{{ $weekly->count() > 12 ? 'false' : 'true' }}">S.Y.</button>
                </div>
                @endif
            </div>
            @if($weekly->isNotEmpty())
            <div class="engage-chart__canvas"><canvas data-engage-chart="weekly" data-chart="{{ json_encode($weeklyPayload) }}" data-range="{{ $weekly->count() > 12 ? '12' : 'all' }}" role="img" aria-label="Actions per week{{ $isFaculty ? '' : ' with active users in the tooltip' }}"></canvas></div>
            <details class="compliance-chart__table">
                <summary>View as table</summary>
                <table class="data-table"><thead><tr><th scope="col">Week of</th><th scope="col">Actions</th>@unless($isFaculty)<th scope="col">Active users</th>@endunless</tr></thead><tbody>
                    @foreach($weekly as $w)<tr><th scope="row">{{ $w['week'] }}</th><td>{{ $w['actions'] }}</td>@unless($isFaculty)<td>{{ $w['active_users'] }}</td>@endunless</tr>@endforeach
                </tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">No activity recorded for this school year yet.</p>
            @endif
        </figure>

        <figure class="engage-chart">
            <figcaption>Activity breakdown @include('partials.ui.help', ['key' => 'breakdown'])<span class="compliance-chart__sub">Share of all actions by type</span></figcaption>
            @if($breakdown->isNotEmpty())
            <div class="engage-donut">
                <div class="engage-donut__canvas"><canvas data-engage-chart="donut" data-chart="{{ json_encode($donutPayload) }}" role="img" aria-label="Share of actions by type"></canvas></div>
                <ul class="engage-legend">
                    @foreach($top as $i => $item)
                    <li><i class="engage-legend__swatch" data-swatch="{{ $i }}" aria-hidden="true"></i><span>{{ $item['label'] }}</span><b>{{ round($item['count'] * 100 / $breakdownTotal, 1) }}%</b><em>{{ number_format($item['count']) }}</em></li>
                    @endforeach
                </ul>
            </div>
            <details class="compliance-chart__table">
                <summary>View all {{ $breakdown->count() }} types</summary>
                <table class="data-table"><tbody>
                    @foreach($breakdown as $b)<tr><th scope="row">{{ $b['type'] }}</th><td>{{ number_format($b['count']) }}</td><td>{{ round($b['count'] * 100 / $breakdownTotal, 1) }}%</td></tr>@endforeach
                </tbody></table>
            </details>
            @else
            <p class="compliance-chart__empty">No activity recorded for this school year yet.</p>
            @endif
        </figure>
    </div>

    @if($people !== [])
    <div class="engage-people" data-engage-people>
        <div class="engage-people__bar">
            <h4>People</h4>
            <div class="engage-seg" role="group" aria-label="Role">
                <button type="button" data-engage-role="" aria-pressed="true">All <span>{{ count($people) }}</span></button>
                <button type="button" data-engage-role="Faculty" aria-pressed="false">Faculty <span>{{ $roleCounts['Faculty'] ?? 0 }}</span></button>
                <button type="button" data-engage-role="Coordinator" aria-pressed="false">Coordinators <span>{{ $roleCounts['Coordinator'] ?? 0 }}</span></button>
            </div>
            <label class="engage-people__search"><span class="sr-only">Search people</span><input type="search" class="form-control" placeholder="Search name or program" data-engage-search autocomplete="off"></label>
        </div>
        <div class="overflow-x-auto">
        <table class="data-table engage-table">
            <thead><tr>
                <th scope="col"><button type="button" data-engage-sort="name">Name</button></th>
                <th scope="col">Program</th>
                <th scope="col"><button type="button" data-engage-sort="status">Status</button> @include('partials.ui.help', ['key' => 'peopleStatus'])</th>
                <th scope="col"><button type="button" data-engage-sort="last">Last active</button></th>
                <th scope="col" class="is-num"><button type="button" data-engage-sort="logins">Logins</button></th>
                <th scope="col" class="is-num"><button type="button" data-engage-sort="uploads">Uploads</button></th>
                <th scope="col"><button type="button" data-engage-sort="actions" aria-sort="descending">Actions</button></th>
            </tr></thead>
            <tbody>
            @foreach($people as $i => $p)
                <tr data-row data-role="{{ $p['role'] }}" data-name="{{ mb_strtolower($p['name']) }}" data-search="{{ mb_strtolower($p['name'].' '.$p['program'].' '.$p['role']) }}" data-status="{{ array_search($p['status'], array_keys($statusLabels)) }}" data-last="{{ $p['lastActive'] ?? '' }}" data-logins="{{ $p['logins'] }}" data-uploads="{{ $p['uploads'] }}" data-actions="{{ $p['actions'] }}">
                    <th scope="row"><button type="button" class="engage-name" data-engage-person="{{ $p['id'] }}" aria-haspopup="dialog">{{ $p['name'] }}</button><span class="engage-role">{{ $p['role'] }}</span></th>
                    <td>{{ $p['program'] }}</td>
                    <td><span class="engage-status engage-status--{{ $p['status'] }}">{{ $statusLabels[$p['status']] }}</span>@if($p['neverUploaded'])<span class="engage-status engage-status--noupload">No upload</span>@endif</td>
                    <td class="engage-muted">{{ $p['lastActiveLabel'] }}</td>
                    <td class="is-num">{{ $p['logins'] }}</td>
                    <td class="is-num">{{ $p['uploads'] }}</td>
                    <td><span class="engage-share"><span class="engage-share__track" aria-hidden="true"><span style="width: {{ min(100, $p['share']) }}%"></span></span><b>{{ number_format($p['actions']) }}</b><em>{{ $p['share'] }}%</em></span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>
        <div class="engage-people__foot">
            <p class="engage-muted" data-engage-count></p>
            <button type="button" class="btn btn-secondary btn-sm" data-engage-more hidden>Show all</button>
        </div>
        <p class="compliance-chart__note">Active = activity in the last {{ \App\Services\EngagementAnalyticsService::ACTIVE_DAYS }} days · Quiet = {{ \App\Services\EngagementAnalyticsService::ACTIVE_DAYS + 1 }}–{{ \App\Services\EngagementAnalyticsService::QUIET_DAYS }} days · Inactive = longer or never. Click a name for recent activity.</p>
    </div>

    <script type="application/json" data-engage-data>@json($engageData)</script>
    <dialog class="ui-dialog engage-dialog" data-engage-dialog aria-labelledby="engage-person-title">
        <header class="ui-dialog__head">
            <div>
                <h2 id="engage-person-title" class="ui-dialog__title" data-engage-title></h2>
                <p class="ui-dialog__subtitle" data-engage-subtitle></p>
            </div>
            <button type="button" class="ui-dialog__close" data-dialog-close aria-label="Close">&times;</button>
        </header>
        <div class="ui-dialog__body">
            <p class="engage-dialog__label">Actions per week, last 12 weeks</p>
            <div class="engage-dialog__chart"><canvas data-engage-person-chart role="img" aria-label="Actions per week for this person, last 12 weeks"></canvas></div>
            <p class="engage-dialog__label">Latest actions</p>
            <ol class="engage-recent" data-engage-recent></ol>
        </div>
    </dialog>
    @elseif($k === null)
        <div class="p-4">@include('partials.ui.empty-state', ['title' => 'No people in scope', 'text' => 'No active Faculty or Coordinators match these filters.'])</div>
    @endif
    @endif
</section>
