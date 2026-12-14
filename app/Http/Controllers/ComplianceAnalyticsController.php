<?php

namespace App\Http\Controllers;

use App\Models\DashboardLog;
use App\Models\Notification;
use App\Models\User;
use App\Services\ComplianceAnalyticsService;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** CSV export and manual reminders for the submission compliance analytics. Scope comes from the service. */
class ComplianceAnalyticsController extends Controller
{
    public function __construct(private readonly ComplianceAnalyticsService $compliance) {}

    public function export(Request $request)
    {
        $viewer = $request->user();
        $filters = $this->compliance->filters($viewer, $request->query());
        $rows = $this->compliance->filterRows($this->compliance->rows($viewer, $filters['school_year_id'], $filters['semester'], $filters['program']), $filters);
        $rows = match ($filters['status']) {
            'submitted' => $rows->whereIn('status', ['on_time', 'late']),
            'not_submitted' => $rows->whereIn('status', ['not_submitted', 'not_yet_due']),
            'late' => $rows->where('status', 'late'),
            default => $rows,
        };
        $name = 'submission-compliance-'.$filters['school_year'].'-'.$filters['semester'].'.csv';

        DashboardLog::create([
            'user_id' => $viewer->id,
            'activity' => 'Exported submission compliance ('.$filters['semester'].' Sem '.$filters['school_year'].')',
            'activity_type' => 'compliance_exported',
            'visibility' => 'own',
        ]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Faculty', 'Program', 'Course', 'Course title', 'File', 'Status', 'Submitted at', 'Due at']);
            foreach ($rows as $row) {
                fputcsv($out, array_map([$this, 'safeCell'], [
                    $row['name'], $row['program'], $row['course'], $row['course_title'], $row['label'],
                    ComplianceAnalyticsService::STATUSES[$row['status']],
                    $row['submitted_at']?->format('Y-m-d H:i') ?? '', $row['due_at']?->format('Y-m-d H:i') ?? '',
                ]));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** Dean office / Coordinator: remind one faculty member about their missing files (once a day per person + file group). */
    public function remind(Request $request)
    {
        $viewer = $request->user();
        abort_unless($viewer->hasOversightAccess() || $viewer->isProgramCoordinator(), 403);
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'item' => ['nullable', Rule::in(array_keys(ComplianceAnalyticsService::ITEMS))],
            'term' => ['nullable', Rule::in(array_keys(ComplianceAnalyticsService::TERMS))],
        ]);
        $filters = $this->compliance->filters($viewer, $request->all());
        $rows = $this->compliance->filterRows(
            $this->compliance->rows($viewer, $filters['school_year_id'], $filters['semester'], $filters['program']),
            ['term' => $validated['term'] ?? null, 'item' => $validated['item'] ?? null, 'q' => ''] + $filters,
        )->where('user_id', (int) $validated['user_id']);
        // Not in the viewer's scope (or nothing expected) looks the same as not found.
        abort_if($rows->isEmpty(), 404);
        $missing = $rows->whereIn('status', ['not_submitted', 'not_yet_due']);
        if ($missing->isEmpty()) {
            return back()->with('success', 'Nothing to remind: every file in this view is already submitted.');
        }

        $key = 'compliance-remind:'.$validated['user_id'].':'.$filters['school_year'].':'.$filters['semester'].':'.($validated['term'] ?? 'all').':'.($validated['item'] ?? 'all').':'.now()->toDateString();
        if (!Cache::add($key, $viewer->id, now()->endOfDay())) {
            return back()->with('error', 'A reminder for these files was already sent today.');
        }

        $target = User::with('role')->findOrFail($validated['user_id']);
        $list = $missing->map(fn ($r) => $r['course'].' '.$r['label'])->values();
        $sender = EmailNotificationService::displayName($viewer);
        $url = \Illuminate\Support\Facades\Route::has('faculty.documents')
            ? route('faculty.documents', ['tab' => $missing->first()['term'] ? 'exam-questionnaires' : 'teaching-guides'])
            : url('/');
        app(EmailNotificationService::class)->mirror(Notification::create([
            'user_id' => $target->id,
            'message' => $sender.' reminded you to submit ('.$filters['semester'].' Sem): '.$list->take(15)->implode(', ').($list->count() > 15 ? ' and '.($list->count() - 15).' more' : '').'.',
            'tone' => Notification::TONE_DANGER,
            'action_url' => $url,
        ]), 'Reminder: files to submit', EmailNotificationService::lines(...[
            EmailNotificationService::senderLabel($viewer).' reminded you to submit the following files for the '.$filters['semester'].' Semester:',
            ...$list->take(15)->map(fn ($file) => '• '.$file)->all(),
            $list->count() > 15 ? 'and '.($list->count() - 15).' more.' : null,
            'Please upload them through the Submission Board as soon as possible.',
        ]));

        DashboardLog::create([
            'user_id' => $viewer->id,
            'target_user_id' => $target->id,
            'activity' => 'Sent a submission reminder to '.EmailNotificationService::displayName($target).' ('.$list->count().' file(s))',
            'activity_type' => 'compliance_reminder',
            'visibility' => 'own',
        ]);

        return back()->with('success', 'Reminder sent to '.EmailNotificationService::displayName($target).' ('.$list->count().' missing file(s)).');
    }

    /** Stop spreadsheet formula injection from names or titles. */
    private function safeCell($value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
