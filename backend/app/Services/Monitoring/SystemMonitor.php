<?php

namespace App\Services\Monitoring;

use App\Models\Campaign;
use App\Models\SystemLog;
use App\Models\WhatsAppAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Health checks run every five minutes by the scheduler (system:check). Each check returns
 * ok, warning or critical with a plain sentence. Alerts go out only when a problem appears or
 * clears, never repeatedly for the same problem.
 */
class SystemMonitor
{
    public const CACHE_KEY = 'system:last_check';

    public const BACKUP_KEY = 'system:last_backup_at';

    /** @return list<array{key: string, label: string, level: string, message: string}> */
    public function run(): array
    {
        $checks = [
            $this->check('database', 'Database', fn () => $this->database()),
            $this->check('redis', 'Redis (queues)', fn () => $this->redis()),
            $this->check('workers', 'Queue workers', fn () => $this->workers()),
            $this->check('queues', 'Queue backlog', fn () => $this->queues()),
            $this->check('failed_jobs', 'Failed jobs', fn () => $this->failedJobs()),
            $this->check('webhooks', 'Webhook processing', fn () => $this->webhooks()),
            $this->check('whatsapp', 'WhatsApp number', fn () => $this->whatsapp()),
            $this->check('campaigns', 'Campaigns', fn () => $this->campaigns()),
            $this->check('disk', 'Disk space', fn () => $this->disk()),
            $this->check('backup', 'Backups', fn () => $this->backup()),
        ];

        $previous = Cache::get(self::CACHE_KEY)['checks'] ?? [];
        $this->alertOnChanges($previous, $checks);
        Cache::forever(self::CACHE_KEY, ['checked_at' => now()->toIso8601String(), 'checks' => $checks]);

        return $checks;
    }

    public function last(): ?array
    {
        return Cache::get(self::CACHE_KEY);
    }

    public function markBackup(): void
    {
        Cache::forever(self::BACKUP_KEY, now()->toIso8601String());
    }

    // ------------------------------------------------------------------ checks

    private function database(): array
    {
        DB::select('SELECT 1');

        return ['ok', 'Reachable.'];
    }

    private function redis(): array
    {
        Redis::connection()->ping();
        $info = Redis::connection()->command('info', ['memory']);
        $used = (int) ($info['used_memory'] ?? $info['Memory']['used_memory'] ?? 0);
        $max = (int) ($info['maxmemory'] ?? $info['Memory']['maxmemory'] ?? 0);
        if ($max > 0 && $used / $max > 0.85) {
            return ['warning', sprintf('Memory %d%% full. Queues stop accepting jobs when it is full.', $used * 100 / $max)];
        }

        return ['ok', 'Reachable.'];
    }

    private function workers(): array
    {
        $masters = collect(app(MasterSupervisorRepository::class)->all());
        if ($masters->isEmpty()) {
            return ['critical', 'No Horizon worker is running: campaigns and webhooks are not being processed.'];
        }
        $paused = $masters->where('status', 'paused')->count();
        $names = $masters->pluck('environment')->filter()->unique()->values()->all();
        if ($paused) {
            return ['warning', "{$paused} Horizon worker group is paused."];
        }
        if ($names && ! (in_array('campaign', $names, true) || in_array('local', $names, true))) {
            return ['critical', 'The campaign worker is not running.'];
        }
        if ($names && ! (in_array('webhooks', $names, true) || in_array('local', $names, true))) {
            return ['critical', 'The webhook worker is not running: delivery updates and replies are waiting.'];
        }

        return ['ok', 'Running: '.implode(', ', $names ?: ['default']).'.'];
    }

    private function queues(): array
    {
        $depth = fn (string $q) => (int) Redis::connection()->llen('queues:'.$q);
        $webhooks = $depth('webhooks');
        $control = $depth('campaign-control');
        if ($webhooks > 20000) {
            return ['warning', "{$webhooks} webhook events are waiting. Delivery and read figures will lag."];
        }
        if ($control > 50) {
            return ['warning', "{$control} campaign control jobs are waiting."];
        }

        return ['ok', "Webhooks waiting: {$webhooks}. Sends waiting: {$depth('whatsapp-send')}."];
    }

    private function failedJobs(): array
    {
        $recent = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();
        if ($recent > 0) {
            return ['warning', "{$recent} job".($recent === 1 ? '' : 's').' failed in the last hour. See Horizon, Failed jobs.'];
        }

        return ['ok', 'None in the last hour.'];
    }

    private function webhooks(): array
    {
        $stuck = DB::table('whatsapp_webhook_events')->whereIn('processing_status', ['pending', 'processing'])
            ->where('created_at', '<', now()->subMinutes(15))->count();
        $failed = DB::table('whatsapp_webhook_events')->where('processing_status', 'failed')->where('created_at', '>=', now()->subDay())->count();
        if ($stuck > 100) {
            return ['critical', "{$stuck} webhook events have waited more than 15 minutes."];
        }
        if ($failed > 0 || $stuck > 0) {
            return ['warning', trim(($stuck ? "{$stuck} waiting over 15 minutes. " : '').($failed ? "{$failed} failed in the last 24 hours." : ''))];
        }
        $last = DB::table('whatsapp_webhook_events')->max('created_at');

        return ['ok', $last ? 'Last event received '.Carbon::parse($last, 'UTC')->diffForHumans().'.' : 'No events received yet.'];
    }

    private function whatsapp(): array
    {
        $accounts = WhatsAppAccount::where('connection_status', '!=', 'disconnected')->get();
        if ($accounts->isEmpty()) {
            return ['warning', 'No WhatsApp number is connected.'];
        }
        $issues = [];
        $level = 'ok';
        foreach ($accounts as $a) {
            $name = $a->display_phone ?: $a->phone_number_id;
            if ($a->connection_status === 'error' || $a->last_error) {
                $issues[] = "{$name}: ".($a->last_error ?: 'connection error').'.';
                $level = 'critical';
            }
            if ($a->health_status === 'blocked') {
                $issues[] = "{$name}: Meta reports it cannot send messages.";
                $level = 'critical';
            } elseif ($a->health_status === 'limited') {
                $issues[] = "{$name}: Meta reports limited sending.";
                $level = $level === 'ok' ? 'warning' : $level;
            }
            if (strtoupper((string) $a->quality_rating) === 'RED') {
                $issues[] = "{$name}: quality rating is low (red).";
                $level = $level === 'ok' ? 'warning' : $level;
            }
            if ($a->last_health_check_at && $a->last_health_check_at->lt(now()->subHour())) {
                $issues[] = "{$name}: status not refreshed for over an hour.";
                $level = $level === 'ok' ? 'warning' : $level;
            }
        }

        return [$level, $issues ? implode(' ', $issues) : 'Connected and healthy.'];
    }

    private function campaigns(): array
    {
        $auto = Campaign::where('status', 'PAUSED')->whereNotNull('pause_reason')->get(['name', 'pause_reason']);
        if ($auto->isNotEmpty()) {
            return ['warning', $auto->map(fn ($c) => "\"{$c->name}\" paused: {$c->pause_reason}")->implode(' ')];
        }
        $stalled = Campaign::where('status', 'SENDING')->where('updated_at', '<', now()->subMinutes(30))->count();
        if ($stalled) {
            return ['warning', "{$stalled} sending campaign".($stalled === 1 ? ' has' : 's have').' not progressed for 30 minutes (often the 24-hour limit; check the campaign).'];
        }

        return ['ok', Campaign::where('status', 'SENDING')->count().' sending now.'];
    }

    private function disk(): array
    {
        $path = storage_path();
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (! $free || ! $total) {
            return ['warning', 'Could not read disk space.'];
        }
        $pct = $free * 100 / $total;
        $gb = round($free / 1073741824, 1);
        if ($pct < 5) {
            return ['critical', "Only {$gb} GB ({$this->round($pct)}%) free."];
        }
        if ($pct < 15) {
            return ['warning', "{$gb} GB ({$this->round($pct)}%) free."];
        }

        return ['ok', "{$gb} GB free."];
    }

    private function backup(): array
    {
        $last = Cache::get(self::BACKUP_KEY);
        if (! $last) {
            return ['warning', 'No backup recorded yet. Schedule infrastructure/scripts/backup.sh (see DEPLOYMENT.md).'];
        }
        $at = Carbon::parse($last);
        if ($at->lt(now()->subHours(26))) {
            return ['warning', 'Last backup was '.$at->diffForHumans().'.'];
        }

        return ['ok', 'Last backup '.$at->diffForHumans().'.'];
    }

    // ------------------------------------------------------------------ helpers

    private function check(string $key, string $label, callable $fn): array
    {
        try {
            [$level, $message] = $fn();
        } catch (Throwable $e) {
            [$level, $message] = ['critical', 'Check failed: '.mb_substr($e->getMessage(), 0, 200)];
        }

        return ['key' => $key, 'label' => $label, 'level' => $level, 'message' => $message];
    }

    private function round(float $v): string
    {
        return number_format($v, 1);
    }

    /** Sends one alert listing what newly went wrong and what recovered. */
    private function alertOnChanges(array $previous, array $current): void
    {
        $before = collect($previous)->keyBy('key');
        $new = [];
        $fixed = [];
        foreach ($current as $c) {
            $old = $before->get($c['key'])['level'] ?? 'ok';
            if ($c['level'] !== 'ok' && ($old === 'ok' || ($old === 'warning' && $c['level'] === 'critical'))) {
                $new[] = $c;
            } elseif ($c['level'] === 'ok' && $old !== 'ok') {
                $fixed[] = $c;
            }
        }
        if (! $new && ! $fixed) {
            return;
        }
        $lines = array_merge(
            array_map(fn ($c) => strtoupper($c['level']).": {$c['label']}. {$c['message']}", $new),
            array_map(fn ($c) => "RESOLVED: {$c['label']}. {$c['message']}", $fixed),
        );
        $subject = config('app.name').': '.($new ? count($new).' new problem'.(count($new) === 1 ? '' : 's') : 'problems resolved');
        $text = $subject."\n".implode("\n", $lines);

        SystemLog::create(['level' => $new ? 'warning' : 'info', 'event' => 'system.check_changed', 'context_json' => ['new' => $new, 'resolved' => $fixed]]);

        if ($to = config('monitoring.alert_email')) {
            try {
                Mail::raw($text."\n\nOpen Settings, System health, for details.", fn ($m) => $m->to($to)->subject($subject));
            } catch (Throwable $e) {
                Log::warning('monitoring.alert_email_failed', ['error' => $e->getMessage()]);
            }
        }
        if ($url = config('monitoring.alert_webhook_url')) {
            try {
                // "text" works for Slack and Google Chat, "content" for Discord.
                Http::timeout(10)->post($url, ['text' => $text, 'content' => mb_substr($text, 0, 1900)]);
            } catch (Throwable $e) {
                Log::warning('monitoring.alert_webhook_failed', ['error' => $e->getMessage()]);
            }
        }
    }
}
