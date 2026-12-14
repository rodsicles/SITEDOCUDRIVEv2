<?php

namespace App\Console\Commands;

use App\Services\DueReminderService;
use Illuminate\Console\Command;

class SendDueReminders extends Command
{
    protected $signature = 'notifications:due-reminders';

    protected $description = 'Send in-app and email reminders (3 and 1 day before) for tasks, document requests, TG/TOS submission deadlines and calendar Deadline events, plus overdue deadline notices';

    public function handle(DueReminderService $reminders): int
    {
        $sent = $reminders->sendDue();
        $this->info("Due reminders sent: {$sent['tasks']} task(s), {$sent['requests']} document request(s), "
            ."{$sent['deadlines']} submission deadline(s), {$sent['events']} calendar deadline(s), {$sent['overdue']} overdue notice(s).");

        return self::SUCCESS;
    }
}
