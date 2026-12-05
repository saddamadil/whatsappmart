<?php

namespace App\Console\Commands;

use App\Services\Monitoring\SystemMonitor;
use Illuminate\Console\Command;

/** Called by infrastructure/scripts/backup.sh after a successful backup, so the health check can see it. */
class MarkBackup extends Command
{
    protected $signature = 'system:backup-done';

    protected $description = 'Record that a backup just completed';

    public function handle(SystemMonitor $monitor): int
    {
        $monitor->markBackup();
        $this->info('Backup recorded.');

        return self::SUCCESS;
    }
}
