<?php

namespace App\Console\Commands;

use App\Services\Monitoring\SystemMonitor;
use Illuminate\Console\Command;

class SystemCheck extends Command
{
    protected $signature = 'system:check';

    protected $description = 'Run the health checks, store the result and alert on changes';

    public function handle(SystemMonitor $monitor): int
    {
        $checks = $monitor->run();
        foreach ($checks as $c) {
            $this->line(str_pad(strtoupper($c['level']), 9).str_pad($c['label'], 20).$c['message']);
        }

        return collect($checks)->contains('level', 'critical') ? self::FAILURE : self::SUCCESS;
    }
}
