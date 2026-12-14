<?php

namespace App\Console\Commands;

use App\Services\ComplianceAnalyticsService;
use Illuminate\Console\Command;

class SnapshotCompliance extends Command
{
    protected $signature = 'compliance:snapshot';

    protected $description = 'Save today\'s TG/LB/TOS/TOQ submission counts per program for both semesters of the active school year (Analytics progress chart)';

    public function handle(ComplianceAnalyticsService $compliance): int
    {
        $saved = $compliance->takeSnapshot();
        $this->info("Compliance snapshot saved: {$saved} row(s).");

        return self::SUCCESS;
    }
}
