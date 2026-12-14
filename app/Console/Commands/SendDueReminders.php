<?php

namespace App\Console\Commands;

use App\Services\DueReminderService;
use Illuminate\Console\Command;

class SendDueReminders extends Command
{
    protected $signature = 'notifications:due-reminders';

    protected $description = 'Send in-app and email reminders for tasks and document requests due in 3 and 1 day(s)';

    public function handle(DueReminderService $reminders): int
    {
        $sent = $reminders->sendDue();
        $this->info("Due reminders sent: {$sent['tasks']} task(s), {$sent['requests']} document request(s).");

        return self::SUCCESS;
    }
}
