<?php

namespace App\Services;

use App\Models\CalendarEvent;
use App\Models\DocumentRequestRecipient;
use App\Models\Notification;
use App\Models\SubmissionDeadline;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily due-date reminders (in-app + email) for open tasks and document requests,
 * sent N days before the deadline (config mail.reminder_days, default 3 and 1).
 * Each reminder is recorded in due_reminders, so reruns never send it twice.
 */
class DueReminderService
{
    public function __construct(private readonly EmailNotificationService $mail) {}

    /** @return array{tasks: int, requests: int, deadlines: int, events: int, overdue: int} reminders sent */
    public function sendDue(?Carbon $today = null): array
    {
        $sent = ['tasks' => 0, 'requests' => 0, 'deadlines' => 0, 'events' => 0, 'overdue' => 0];
        if (!Schema::hasTable('due_reminders')) {
            return $sent;
        }

        $today = ($today ?? now())->copy()->startOfDay();
        foreach ((array) config('mail.reminder_days', [3, 1]) as $days) {
            $days = (int) $days;
            $date = $today->copy()->addDays($days)->toDateString();
            $sent['tasks'] += $this->taskReminders($date, $days);
            $sent['requests'] += $this->requestReminders($date, $days);
            $sent['deadlines'] += $this->deadlineReminders($date, $days);
            $sent['events'] += $this->calendarDeadlineReminders($date, $days);
        }
        $sent['overdue'] = $this->overdueDeadlines();

        return $sent;
    }

    private function taskReminders(string $date, int $days): int
    {
        $count = 0;
        Task::query()
            ->whereDate('due_date', $date)
            ->whereNotIn('status', ['Completed'])
            ->whereHas('assignedTo', fn ($q) => $q->where('status', 'Active'))
            ->with('assignedTo.role')
            ->chunkById(200, function ($tasks) use ($days, &$count) {
                foreach ($tasks as $task) {
                    $assignee = $task->assignedTo;
                    $url = $assignee->isProgramCoordinator() ? route('coordinator.tasks') : route('faculty.tasks');
                    $count += (int) $this->remind('task', $task->task_id, $assignee, $days,
                        'Reminder: task "'.$task->task_title.'" is due '.$this->when($days).' ('.$task->due_date->format('M d, Y').').',
                        'Task due '.$this->when($days).': '.$task->task_title, $url, EmailNotificationService::lines(
                            'This is a reminder that your task "'.$task->task_title.'" is due '.$this->when($days).', '.$task->due_date->format('F j, Y').'.',
                            'Current status: '.$task->status.'.',
                            'Please complete it and upload any required files before the due date.',
                        ));
                }
            }, 'task_id');

        return $count;
    }

    private function requestReminders(string $date, int $days): int
    {
        $count = 0;
        DocumentRequestRecipient::query()
            ->whereIn('status', ['pending', 'changes_requested'])
            ->whereHas('request', fn ($q) => $q->where('status', 'open')->whereDate('due_at', $date))
            ->whereHas('recipient', fn ($q) => $q->where('status', 'Active'))
            ->with(['request', 'recipient'])
            ->chunkById(200, function ($rows) use ($days, &$count) {
                foreach ($rows as $row) {
                    $item = $row->request;
                    $count += (int) $this->remind('document_request', $item->id, $row->recipient, $days,
                        'Reminder: document request "'.$item->title.'" is due '.$this->when($days).' ('.$item->due_at->format('M d, Y g:i A').').'
                            .($row->status === 'changes_requested' ? ' A correction was requested.' : ''),
                        'Document due '.$this->when($days).': '.$item->title,
                        route('document-requests.index', ['tab' => 'received']),
                        EmailNotificationService::lines(
                            'This is a reminder that the requested document "'.$item->title.'" is due '.$this->when($days).', '.EmailNotificationService::when($item->due_at).'.',
                            $row->status === 'changes_requested' ? 'A correction was requested on your earlier submission. Please upload the corrected file.' : 'You have not submitted this file yet.',
                            'Please submit the file on or before the deadline.',
                        ));
                }
            });

        return $count;
    }

    /** Dean-set TG/LB/TOS/TOQ deadlines: remind each faculty member who is still missing files. */
    private function deadlineReminders(string $date, int $days): int
    {
        if (!SubmissionDeadlineService::available()) {
            return 0;
        }
        $service = app(SubmissionDeadlineService::class);
        $count = 0;
        foreach (SubmissionDeadline::with('schoolYear')->whereDate('due_at', $date)->get() as $deadline) {
            $label = $service->label($deadline);
            foreach ($service->missingFor($deadline, skipRequested: true) as $entry) {
                $count += (int) $this->remind(SubmissionDeadlineService::REMINDER_TYPE, $deadline->id, $entry['user'], $days,
                    'Reminder: '.$label.' ('.$service->termLabel($deadline).') is due '.$this->when($days).' ('.$deadline->due_at->format('M d, Y g:i A').'). Still missing: '.implode(', ', $entry['missing']).'.',
                    $label.' due '.$this->when($days),
                    $service->boardUrl($entry['user'], $deadline),
                    EmailNotificationService::lines(
                        'This is a reminder that '.$label.' ('.$service->termLabel($deadline).') is due '.$this->when($days).', '.EmailNotificationService::when($deadline->due_at).'.',
                        'Files still missing: '.implode(', ', $entry['missing']).'.',
                        'Please upload them through the Submission Board on or before the deadline.',
                    ));
            }
        }

        return $count;
    }

    /**
     * After a deadline passes (checked for 14 days): one overdue notice per faculty member still missing files
     * and one summary to the Dean office. Recorded with days_before = 0, so each is sent once.
     */
    private function overdueDeadlines(): int
    {
        if (!SubmissionDeadlineService::available()) {
            return 0;
        }
        $service = app(SubmissionDeadlineService::class);
        $notifications = app(NotificationService::class);
        $count = 0;
        $deadlines = SubmissionDeadline::with('schoolYear')
            ->where('due_at', '<', now())->where('due_at', '>=', now()->subDays(14))->get();
        foreach ($deadlines as $deadline) {
            $missing = $service->missingFor($deadline);
            if ($missing === []) {
                continue;
            }
            $label = $service->label($deadline);
            $term = $service->termLabel($deadline);
            $due = $deadline->due_at->format('M d, Y g:i A');
            foreach ($missing as $entry) {
                $count += (int) $this->remind(SubmissionDeadlineService::REMINDER_TYPE, $deadline->id, $entry['user'], 0,
                    'Overdue: '.$label.' ('.$term.') was due '.$due.'. Please submit: '.implode(', ', $entry['missing']).'.',
                    'Overdue: '.$label,
                    $service->boardUrl($entry['user'], $deadline),
                    EmailNotificationService::lines(
                        'The deadline for '.$label.' ('.$term.') passed on '.EmailNotificationService::when($deadline->due_at).'.',
                        'Files still missing: '.implode(', ', $entry['missing']).'.',
                        'Please upload them through the Submission Board as soon as possible.',
                    ));
            }
            $lines = collect($missing)
                ->map(fn ($e) => EmailNotificationService::displayName($e['user']).' — '.implode(', ', $e['missing']))
                ->sort()->values();
            $summary = $label.' ('.$term.') deadline passed on '.$due.'. '.$lines->count().' faculty have not submitted:'."\n".$lines->implode("\n");
            foreach (User::with('role')->whereIn('id', $notifications->deanAndSecretaryIds())->get() as $dean) {
                $count += (int) $this->remind(SubmissionDeadlineService::OVERDUE_TYPE, $deadline->id, $dean, 0,
                    $summary, 'Missing submissions: '.$label, $service->boardUrl($dean, $deadline),
                    EmailNotificationService::lines(
                        'The deadline for '.$label.' ('.$term.') passed on '.EmailNotificationService::when($deadline->due_at).'.',
                        $lines->count().' faculty member(s) have not submitted all files:',
                        ...$lines->all(),
                    ));
            }
        }

        return $count;
    }

    /** Calendar events of type "Deadline": remind the creator and invited attendees. */
    private function calendarDeadlineReminders(string $date, int $days): int
    {
        $count = 0;
        $events = CalendarEvent::query()
            ->where('event_type', 'Deadline')
            ->where(fn ($q) => $q->where('send_reminder', true)->orWhereNull('send_reminder'))
            ->whereDate('start_datetime', $date)
            ->with('attendees')
            ->get();
        foreach ($events as $event) {
            $ids = $event->attendees->pluck('user_id')->push($event->created_by)->filter()->unique();
            foreach (User::with('role')->whereIn('id', $ids)->where('status', 'Active')->get() as $user) {
                $count += (int) $this->remind('calendar_event', (int) $event->event_id, $user, $days,
                    'Reminder: deadline "'.$event->title.'" is '.$this->when($days).' ('.$event->start_datetime->format('M d, Y g:i A').').',
                    'Deadline '.$this->when($days).': '.$event->title,
                    \Illuminate\Support\Facades\Route::has('calendar.index') ? route('calendar.index') : url('/'),
                    EmailNotificationService::lines(
                        'This is a reminder that the deadline "'.$event->title.'" is '.$this->when($days).', '.EmailNotificationService::when($event->start_datetime).'.',
                    ));
            }
        }

        return $count;
    }

    /** Records the reminder once, then notifies in-app and by email. */
    private function remind(string $type, int $id, User $user, int $days, string $message, string $subject, string $url, ?string $emailBody = null): bool
    {
        $inserted = DB::table('due_reminders')->insertOrIgnore([
            'remindable_type' => $type,
            'remindable_id' => $id,
            'user_id' => $user->id,
            'days_before' => $days,
            'sent_at' => now(),
        ]);
        if ($inserted === 0) {
            return false;
        }

        $this->mail->mirror(Notification::create([
            'user_id' => $user->id,
            'message' => $message,
            'tone' => Notification::TONE_DANGER,
            'action_url' => $url,
        ]), $subject, $emailBody);

        return true;
    }

    private function when(int $days): string
    {
        return $days === 1 ? 'tomorrow' : "in {$days} days";
    }
}
