<?php

namespace App\Services;

use App\Models\DashboardLog;
use App\Models\Document;
use App\Models\DocumentView;
use App\Models\Notification;
use App\Models\SchoolYear;
use App\Models\User;
use App\Support\AcademicYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class EngagementAnalyticsService
{
    /** Status by last activity: Active within ACTIVE_DAYS, Quiet within QUIET_DAYS, else Inactive. */
    public const ACTIVE_DAYS = 7;

    public const QUIET_DAYS = 30;

    public const STATUSES = ['active' => 'Active', 'quiet' => 'Quiet', 'inactive' => 'Inactive'];

    /** Same normalised filters (school year, program scope) the section uses; for the CSV export. */
    public function filters(User $viewer, array $input): array
    {
        return $this->normalizeFilters($viewer, $input);
    }

    public function getEngagement(User $viewer, array $filters = []): array
    {
        $filters = $this->normalizeFilters($viewer, $filters);
        $cacheKey = 'v2_'.$this->cacheKey($viewer, $filters);

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($viewer, $filters) {
            $syId = $filters['school_year_id'];

            $dateRange = $this->schoolYearDateRange($syId);

            if ($viewer->isFaculty()) {
                return $this->buildFacultyEngagement($viewer, $filters, $dateRange);
            }

            $facultyLeaderboard = $this->buildLeaderboard(
                $this->scopedUserIds($viewer, $filters['program'], 'Faculty Employee'),
                $dateRange,
                $viewer
            );

            $coordinatorLeaderboard = $this->buildLeaderboard(
                $this->scopedUserIds($viewer, $filters['program'], 'Program Coordinator'),
                $dateRange,
                $viewer
            );

            $inactiveUsers = $this->findInactiveUsers(
                $this->scopedUserIds($viewer, $filters['program']),
                $dateRange
            );

            $weeklyTrend = $this->aggregateWeeklyTrend(
                $this->scopedUserIds($viewer, $filters['program']),
                $dateRange
            );

            $activityBreakdown = $this->aggregateActivityBreakdown(
                $this->scopedUserIds($viewer, $filters['program']),
                $dateRange
            );

            $weeklyTrend = $this->fillWeeks($weeklyTrend);

            return [
                'engagementFilters' => $filters,
                'engagementOverview' => $this->overview($viewer, $filters, $dateRange),
                'facultyLeaderboard' => $facultyLeaderboard,
                'coordinatorLeaderboard' => $coordinatorLeaderboard,
                'inactiveUsers' => $inactiveUsers,
                'weeklyTrend' => $weeklyTrend,
                'activityBreakdown' => $activityBreakdown,
                'engagementScopeLabel' => $this->scopeLabel($viewer, $filters),
            ];
        });
    }

    protected function buildFacultyEngagement(User $viewer, array $filters, array $dateRange): array
    {
        $userId = $viewer->id;
        $department = (optional($viewer->employee)->program ?? "__unassigned__");

        $myStats = $this->userActivityStats($userId, $dateRange, $filters['school_year_id']);

        $deptPeerIds = User::query()
            ->where('id', '!=', $userId)
            ->where('status', 'Active')
            ->whereHas('role', fn ($q) => $q->where('role_name', 'Faculty Employee'))
            ->when($department, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->where('program', $department)))
            ->pluck('id')
            ->all();

        $deptAvg = $this->departmentAverageStats($deptPeerIds, $dateRange, $filters['school_year_id']);

        $weeklyTrend = $this->fillWeeks($this->userWeeklyTrend($userId, $dateRange));

        return [
            'engagementFilters' => $filters,
            'myEngagementStats' => $myStats,
            'departmentAvgStats' => $deptAvg,
            'weeklyTrend' => $weeklyTrend,
            'engagementScopeLabel' => $this->scopeLabel($viewer, $filters),
            'facultyLeaderboard' => collect(),
            'coordinatorLeaderboard' => collect(),
            'inactiveUsers' => collect(),
            'activityBreakdown' => collect(),
        ];
    }

    protected function userActivityStats(int $userId, array $dateRange, ?int $syId): array
    {
        $logCount = DashboardLog::where('user_id', $userId)
            ->whereBetween('log_date', $dateRange)
            ->count();

        $uploadCount = Document::where('uploaded_by', $userId)
            ->when($syId, fn ($q) => $q->where('school_year_id', $syId))
            ->when(!$syId, fn ($q) => $q->whereBetween('created_at', $dateRange))
            ->count();

        $viewCount = DocumentView::where('user_id', $userId)
            ->whereBetween('viewed_at', $dateRange)
            ->when($syId, fn ($q) => $q->whereHas('document', fn ($dq) => $dq->where('school_year_id', $syId)))
            ->count();

        $notifReadCount = Notification::where('user_id', $userId)
            ->where('is_read', true)
            ->whereBetween('created_at', $dateRange)
            ->count();

        $notifTotal = Notification::where('user_id', $userId)
            ->whereBetween('created_at', $dateRange)
            ->count();

        $loginCount = DashboardLog::where('user_id', $userId)
            ->where('activity_type', 'login')
            ->whereBetween('log_date', $dateRange)
            ->count();

        return [
            'total_actions' => $logCount,
            'uploads' => $uploadCount,
            'document_views' => $viewCount,
            'notifications_read' => $notifReadCount,
            'notifications_total' => $notifTotal,
            'read_rate' => $notifTotal > 0 ? round(($notifReadCount / $notifTotal) * 100, 1) : 0,
            'logins' => $loginCount,
        ];
    }

    protected function departmentAverageStats(array $peerIds, array $dateRange, ?int $syId): array
    {
        if (empty($peerIds)) {
            return [
                'total_actions' => 0, 'uploads' => 0, 'document_views' => 0,
                'notifications_read' => 0, 'notifications_total' => 0,
                'read_rate' => 0, 'logins' => 0,
            ];
        }

        $peerCount = count($peerIds);

        $logCount = DashboardLog::whereIn('user_id', $peerIds)
            ->whereBetween('log_date', $dateRange)
            ->count();

        $uploadCount = Document::whereIn('uploaded_by', $peerIds)
            ->when($syId, fn ($q) => $q->where('school_year_id', $syId))
            ->when(!$syId, fn ($q) => $q->whereBetween('created_at', $dateRange))
            ->count();

        $viewCount = DocumentView::whereIn('user_id', $peerIds)
            ->whereBetween('viewed_at', $dateRange)
            ->when($syId, fn ($q) => $q->whereHas('document', fn ($dq) => $dq->where('school_year_id', $syId)))
            ->count();

        $notifRead = Notification::whereIn('user_id', $peerIds)
            ->where('is_read', true)
            ->whereBetween('created_at', $dateRange)
            ->count();

        $notifTotal = Notification::whereIn('user_id', $peerIds)
            ->whereBetween('created_at', $dateRange)
            ->count();

        $loginCount = DashboardLog::whereIn('user_id', $peerIds)
            ->where('activity_type', 'login')
            ->whereBetween('log_date', $dateRange)
            ->count();

        return [
            'total_actions' => round($logCount / $peerCount),
            'uploads' => round($uploadCount / $peerCount),
            'document_views' => round($viewCount / $peerCount),
            'notifications_read' => round($notifRead / $peerCount),
            'notifications_total' => round($notifTotal / $peerCount),
            'read_rate' => $notifTotal > 0 ? round(($notifRead / $notifTotal) * 100, 1) : 0,
            'logins' => round($loginCount / $peerCount),
        ];
    }

    protected function buildLeaderboard(array $userIds, array $dateRange, User $viewer): Collection
    {
        if (empty($userIds)) {
            return collect();
        }

        $rows = DashboardLog::query()
            ->select('user_id', DB::raw('COUNT(*) as action_count'))
            ->whereIn('user_id', $userIds)
            ->whereBetween('log_date', $dateRange)
            ->groupBy('user_id')
            ->orderByDesc('action_count')
            ->limit(10)
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $users = User::with('employee')
            ->whereIn('id', $rows->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $loginCounts = DashboardLog::query()
            ->select('user_id', DB::raw('COUNT(*) as login_count'))
            ->whereIn('user_id', $rows->pluck('user_id'))
            ->where('activity_type', 'login')
            ->whereBetween('log_date', $dateRange)
            ->groupBy('user_id')
            ->pluck('login_count', 'user_id');

        $uploadCounts = Document::query()
            ->select('uploaded_by', DB::raw('COUNT(*) as upload_count'))
            ->whereIn('uploaded_by', $rows->pluck('user_id'))
            ->whereBetween('created_at', $dateRange)
            ->groupBy('uploaded_by')
            ->pluck('upload_count', 'uploaded_by');

        return $rows->values()->map(function ($row, $index) use ($users, $loginCounts, $uploadCounts) {
            $user = $users->get($row->user_id);

            return [
                'rank' => $index + 1,
                'name' => $user?->employee?->full_name ?? $user?->username ?? 'Unknown',
                'program' => $user?->employee?->program ?? '—',
                'actions' => (int) $row->action_count,
                'logins' => (int) ($loginCounts[$row->user_id] ?? 0),
                'uploads' => (int) ($uploadCounts[$row->user_id] ?? 0),
            ];
        });
    }

    protected function findInactiveUsers(array $userIds, array $dateRange): Collection
    {
        if (empty($userIds)) {
            return collect();
        }

        $activeUserIds = DashboardLog::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('log_date', $dateRange)
            ->distinct()
            ->pluck('user_id')
            ->all();

        $inactiveIds = array_diff($userIds, $activeUserIds);

        if (empty($inactiveIds)) {
            return collect();
        }

        return User::with('employee')
            ->whereIn('id', $inactiveIds)
            ->get()
            ->map(fn ($user) => [
                'name' => $user->employee?->full_name ?? $user->username ?? 'Unknown',
                'program' => $user->employee?->program ?? '—',
                'last_activity' => DashboardLog::where('user_id', $user->id)
                    ->orderByDesc('log_date')
                    ->value('log_date'),
            ])
            ->sortBy('last_activity')
            ->values();
    }

    protected function aggregateWeeklyTrend(array $userIds, array $dateRange): Collection
    {
        if (empty($userIds)) {
            return collect();
        }

        return DashboardLog::query()
            ->select(
                DB::raw('YEARWEEK(log_date, 1) as yw'),
                DB::raw('MIN(DATE(log_date)) as week_start'),
                DB::raw('COUNT(*) as action_count'),
                DB::raw('COUNT(DISTINCT user_id) as active_users')
            )
            ->whereIn('user_id', $userIds)
            ->whereBetween('log_date', $dateRange)
            ->groupBy('yw')
            ->orderBy('yw')
            ->get()
            ->map(fn ($row) => [
                'start' => Carbon::parse($row->week_start)->startOfWeek()->toDateString(),
                'week' => date('M d', strtotime($row->week_start)),
                'actions' => (int) $row->action_count,
                'active_users' => (int) $row->active_users,
            ]);
    }

    protected function userWeeklyTrend(int $userId, array $dateRange): Collection
    {
        return DashboardLog::query()
            ->select(
                DB::raw('YEARWEEK(log_date, 1) as yw'),
                DB::raw('MIN(DATE(log_date)) as week_start'),
                DB::raw('COUNT(*) as action_count')
            )
            ->where('user_id', $userId)
            ->whereBetween('log_date', $dateRange)
            ->groupBy('yw')
            ->orderBy('yw')
            ->get()
            ->map(fn ($row) => [
                'start' => Carbon::parse($row->week_start)->startOfWeek()->toDateString(),
                'week' => date('M d', strtotime($row->week_start)),
                'actions' => (int) $row->action_count,
                'active_users' => 1,
            ]);
    }

    protected function aggregateActivityBreakdown(array $userIds, array $dateRange): Collection
    {
        if (empty($userIds)) {
            return collect();
        }

        return DashboardLog::query()
            ->select('activity_type', DB::raw('COUNT(*) as count'))
            ->whereIn('user_id', $userIds)
            ->whereBetween('log_date', $dateRange)
            ->whereNotNull('activity_type')
            ->groupBy('activity_type')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'type' => ucfirst(str_replace('_', ' ', $row->activity_type)),
                'count' => (int) $row->count,
            ]);
    }

    /**
     * KPI tiles and the people table for the Dean office / Coordinator view.
     * Portable SQL only (no YEARWEEK) so it also runs on the sqlite test database.
     */
    public function overview(User $viewer, array $filters, ?array $dateRange = null): array
    {
        $dateRange ??= $this->schoolYearDateRange($filters['school_year_id']);
        [$from, $to] = [Carbon::parse($dateRange[0])->startOfDay(), Carbon::parse($dateRange[1])->endOfDay()];
        $now = now();
        $ids = $this->scopedUserIds($viewer, $filters['program']);
        $total = count($ids);
        if ($total === 0) {
            return ['kpis' => null, 'people' => [], 'live' => false];
        }
        // Week-over-week changes only make sense while the school year is still running.
        $live = $now->between($from, $to);
        $weekAgo = $now->copy()->subDays(self::ACTIVE_DAYS);
        $twoWeeksAgo = $now->copy()->subDays(self::ACTIVE_DAYS * 2);

        $users = User::with(['employee', 'role'])->whereIn('id', $ids)->get();
        $logs = fn () => DashboardLog::query()->whereIn('user_id', $ids);
        $actions = $logs()->whereBetween('log_date', [$from, $to])->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $logins = $logs()->whereBetween('log_date', [$from, $to])->where('activity_type', 'login')->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $lastActive = $logs()->groupBy('user_id')->selectRaw('user_id, MAX(log_date) as at')->pluck('at', 'user_id');
        $uploads = Document::query()->whereIn('uploaded_by', $ids)->whereBetween('created_at', [$from, $to])->groupBy('uploaded_by')->selectRaw('uploaded_by, COUNT(*) as n')->pluck('n', 'uploaded_by');
        $uploadedBefore = Document::query()->whereIn('uploaded_by', $ids)->whereBetween('created_at', [$from, $weekAgo])->distinct()->pluck('uploaded_by');
        $everUploaded = Document::query()->whereIn('uploaded_by', $ids)->distinct()->pluck('uploaded_by');
        $activeNow = $logs()->where('log_date', '>=', $weekAgo)->distinct()->pluck('user_id');
        $activePrev = $logs()->whereBetween('log_date', [$twoWeeksAgo, $weekAgo])->distinct()->pluck('user_id');
        $actionsNow = $logs()->where('log_date', '>=', $weekAgo)->count();
        $actionsPrev = $logs()->whereBetween('log_date', [$twoWeeksAgo, $weekAgo])->count();

        // Last 12 weeks per person (modal sparkline) and the 10 latest actions.
        $weeksFrom = $now->copy()->startOfWeek()->subWeeks(11);
        $weekly = [];
        $logs()->where('log_date', '>=', $weeksFrom)->get(['user_id', 'log_date'])->each(function ($log) use (&$weekly, $weeksFrom) {
            $index = (int) floor($weeksFrom->diffInDays(Carbon::parse($log->log_date)->startOfWeek()) / 7);
            $weekly[$log->user_id][$index] = ($weekly[$log->user_id][$index] ?? 0) + 1;
        });
        $weekLabels = collect(range(0, 11))->map(fn ($i) => $weeksFrom->copy()->addWeeks($i)->format('M j'))->all();

        $sum = max(array_sum($actions->all()), 1);
        $pct = fn (int $part) => round($part * 100 / $total, 1);
        $people = $users->map(function (User $user) use ($actions, $logins, $uploads, $lastActive, $everUploaded, $weekly, $now, $sum) {
            $last = $lastActive[$user->id] ?? null;
            $days = $last ? (int) floor(Carbon::parse($last)->diffInHours($now) / 24) : null;
            $status = match (true) {
                $days !== null && $days < self::ACTIVE_DAYS => 'active',
                $days !== null && $days <= self::QUIET_DAYS => 'quiet',
                default => 'inactive',
            };
            $count = (int) ($actions[$user->id] ?? 0);

            return [
                'id' => $user->id,
                'name' => $user->employee?->full_name ?: ($user->username ?? 'Unknown'),
                'role' => $user->isProgramCoordinator() ? 'Coordinator' : 'Faculty',
                'program' => $user->employee?->program ?? '—',
                'actions' => $count,
                'share' => round($count * 100 / $sum, 1),
                'logins' => (int) ($logins[$user->id] ?? 0),
                'uploads' => (int) ($uploads[$user->id] ?? 0),
                'neverUploaded' => !$everUploaded->contains($user->id),
                'lastActive' => $last ? Carbon::parse($last)->toIso8601String() : null,
                'lastActiveLabel' => $last ? Carbon::parse($last)->diffForHumans() : 'Never',
                'status' => $status,
                'weekly' => array_map(fn ($i) => $weekly[$user->id][$i] ?? 0, range(0, 11)),
            ];
        })->sortByDesc('actions')->values();

        // Latest 10 actions per person, read once for everyone in scope.
        $recent = [];
        $logs()->orderByDesc('log_date')->limit(max(200, $total * 10))->get(['user_id', 'activity', 'activity_type', 'log_date'])
            ->each(function ($log) use (&$recent) {
                if (count($recent[$log->user_id] ?? []) < 10) {
                    $recent[$log->user_id][] = [
                        'text' => (string) ($log->activity ?: ucfirst(str_replace('_', ' ', (string) $log->activity_type))),
                        'when' => Carbon::parse($log->log_date)->format('M j, g:i A'),
                    ];
                }
            });

        $change = fn (float $nowValue, float $before) => round($nowValue - $before, 1);

        // Uploaded tile per semester (SITE calendar windows); change vs a week ago only while that window is running.
        $uploadedBy = ['sy' => ['count' => $uploads->count(), 'rate' => $pct($uploads->count()), 'change' => $live ? $change($pct($uploads->count()), $pct($uploadedBefore->count())) : null, 'label' => 'S.Y.']];
        foreach ([\App\Support\SchoolTerm::FIRST, \App\Support\SchoolTerm::SECOND] as $term) {
            [$semFrom, $semTo] = \App\Support\SchoolTerm::window((int) $filters['school_year'], $term);
            $semUploaders = Document::query()->whereIn('uploaded_by', $ids)->whereBetween('created_at', [$semFrom, $semTo])->distinct()->pluck('uploaded_by');
            $semBefore = $now->between($semFrom, $semTo)
                ? Document::query()->whereIn('uploaded_by', $ids)->whereBetween('created_at', [$semFrom, $weekAgo])->distinct()->count('uploaded_by')
                : null;
            $uploadedBy[$term] = [
                'count' => $semUploaders->count(),
                'rate' => $pct($semUploaders->count()),
                'change' => $semBefore === null ? null : $change($pct($semUploaders->count()), $pct($semBefore)),
                'label' => $term.' Sem',
                'started' => $now->gte($semFrom),
            ];
        }

        return [
            'live' => $live,
            'weekLabels' => $weekLabels,
            'recent' => $recent,
            'people' => $people->all(),
            'kpis' => [
                'total' => $total,
                'active' => ['count' => $activeNow->count(), 'rate' => $pct($activeNow->count()), 'change' => $live ? $change($pct($activeNow->count()), $pct($activePrev->count())) : null],
                'actions' => ['count' => array_sum($actions->all()), 'last7' => $actionsNow, 'change' => $live && $actionsPrev > 0 ? round(($actionsNow - $actionsPrev) * 100 / $actionsPrev, 1) : null],
                'uploaded' => $uploadedBy['sy'],
                'uploadedBy' => $uploadedBy,
                'neverUploaded' => ['count' => $total - $everUploaded->count(), 'rate' => $pct($total - $everUploaded->count())],
            ],
        ];
    }

    /** Fill weeks with no activity so the line chart has evenly spaced points (keys: start, week, actions, active_users). */
    protected function fillWeeks(Collection $weeks): Collection
    {
        if ($weeks->count() < 2 || !isset($weeks->first()['start'])) {
            return $weeks->values();
        }
        $byStart = $weeks->keyBy('start');
        $out = collect();
        $cursor = Carbon::parse($weeks->first()['start']);
        $last = Carbon::parse($weeks->last()['start']);
        while ($cursor->lte($last) && $out->count() < 60) {
            $key = $cursor->toDateString();
            $out->push($byStart[$key] ?? ['start' => $key, 'week' => $cursor->format('M d'), 'actions' => 0, 'active_users' => 0]);
            $cursor->addWeek();
        }

        return $out;
    }

    protected function scopedUserIds(User $viewer, ?string $department, ?string $roleName = null): array
    {
        $query = User::query()->where('status', 'Active');

        if ($roleName) {
            $query->whereHas('role', fn ($q) => $q->where('role_name', $roleName));
        } else {
            $query->whereHas('role', fn ($q) => $q->whereIn('role_name', ['Faculty Employee', 'Program Coordinator']));
        }

        $programs = $department ? [$department] : \App\Support\CourseCatalog::programsForUser($viewer);
        if ($programs !== null) {
            $query->whereHas('employee', fn ($q) => $q->whereIn('program', $programs));
        }

        return $query->pluck('id')->all();
    }

    protected function schoolYearDateRange(?int $syId): array
    {
        if ($syId) {
            $sy = SchoolYear::find($syId);
            if ($sy) {
                $start = $sy->start_year . '-06-01';
                $end = $sy->end_year . '-05-31';
                return [$start, $end];
            }
        }

        return [now()->subYear()->toDateString(), now()->toDateString()];
    }

    protected function normalizeFilters(User $viewer, array $filters): array
    {
        $schoolYear = !empty($filters['school_year'])
            ? (int) $filters['school_year']
            : null;

        if (!$schoolYear) {
            $active = SchoolYear::active();
            $schoolYear = $active?->start_year ?? AcademicYear::currentStartYear();
        }

        $department = $filters['program'] ?? null;
        if ($viewer->isProgramCoordinator()) {
            $department = \App\Support\CoordinatorDepartment::handles($viewer, $department) ? $department : null;
        } elseif ($viewer->isFaculty()) {
            $department = (optional($viewer->employee)->program ?? "__unassigned__");
        } elseif ($department && !in_array($department, \App\Models\Program::codes(), true)) {
            $department = null;
        }

        return [
            'school_year' => $schoolYear,
            'academic_year' => AcademicYear::rangeString($schoolYear),
            'school_year_id' => SchoolYear::where('start_year', $schoolYear)->value('id'),
            'program' => $department,
        ];
    }

    protected function cacheKey(User $viewer, array $filters): string
    {
        return 'engagement_analytics_' . md5(json_encode([
            'role' => $viewer->role->role_name ?? 'user',
            'user' => $viewer->id,
            'programs' => \App\Support\CoordinatorDepartment::programs($viewer),
            'filters' => $filters,
        ]));
    }

    protected function scopeLabel(User $viewer, array $filters): string
    {
        $parts = [AcademicYear::label((int) $filters['school_year'])];

        if ($viewer->isDeanOrSecretary()) {
            $parts[] = $filters['program'] ?: 'All Departments';
        } elseif ($viewer->isProgramCoordinator()) {
            $parts[] = $filters['program'] ?: implode(', ', \App\Support\CoordinatorDepartment::programs($viewer));
        } elseif ($viewer->isFaculty()) {
            $parts[] = 'Your activity';
        }

        return implode(' · ', $parts);
    }
}
