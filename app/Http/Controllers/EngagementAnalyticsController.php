<?php

namespace App\Http\Controllers;

use App\Models\DashboardLog;
use App\Services\EngagementAnalyticsService;
use Illuminate\Http\Request;

/** CSV export of the Analytics engagement people table. Scope comes from the service (Dean office: all, Coordinator: handled programs). */
class EngagementAnalyticsController extends Controller
{
    public function __construct(private readonly EngagementAnalyticsService $engagement) {}

    public function export(Request $request)
    {
        $viewer = $request->user();
        abort_if($viewer->isFaculty(), 403);
        $filters = $this->engagement->filters($viewer, $request->query());
        $people = $this->engagement->overview($viewer, $filters)['people'];
        $role = $request->query('role');
        if (in_array($role, ['Faculty', 'Coordinator'], true)) {
            $people = array_values(array_filter($people, fn ($p) => $p['role'] === $role));
        }

        DashboardLog::create([
            'user_id' => $viewer->id,
            'activity' => 'Exported engagement activity (S.Y. '.$filters['school_year'].')',
            'activity_type' => 'engagement_exported',
            'visibility' => 'own',
        ]);

        return response()->streamDownload(function () use ($people) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Role', 'Program', 'Status', 'Last active', 'Actions', 'Share of actions (%)', 'Logins', 'Uploads', 'Never uploaded']);
            foreach ($people as $p) {
                fputcsv($out, array_map([$this, 'safeCell'], [
                    $p['name'], $p['role'], $p['program'], EngagementAnalyticsService::STATUSES[$p['status']],
                    $p['lastActive'] ? substr($p['lastActive'], 0, 16) : 'Never',
                    $p['actions'], $p['share'], $p['logins'], $p['uploads'], $p['neverUploaded'] ? 'Yes' : 'No',
                ]));
            }
            fclose($out);
        }, 'engagement-'.$filters['school_year'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function safeCell($value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
