<?php

namespace App\Services;

use App\Models\DocumentRequestRecipient;
use App\Models\Notification;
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

    /** @return array{tasks: int, requests: int} reminders sent */
    public function sendDue(?Carbon $today = null): array
    {
        $sent = ['tasks' => 0, 'requests' => 0];
        if (!Schema::hasTable('due_reminders')) {
            return $sent;
        }

        $today = ($today ?? now())->copy()->startOfDay();
        foreach ((array) config('mail.reminder_days', [3, 1]) as $days) {
            $days = (int) $days;
            $date = $today->copy()->addDays($days)->toDateString();
            $sent['tasks'] += $this->taskReminders($date, $days);
            $sent['requests'] += $this->requestReminders($date, $days);
        }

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
                        'Task due '.$this->when($days).': '.$task->task_title, $url);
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
                        route('document-requests.index', ['tab' => 'received']));
                }
            });

        return $count;
    }

    /** Records the reminder once, then notifies in-app and by email. */
    private function remind(string $type, int $id, User $user, int $days, string $message, string $subject, string $url): bool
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
        ]), $subject);

        return true;
    }

    private function when(int $days): string
    {
        return $days === 1 ? 'tomorrow' : "in {$days} days";
    }
}
