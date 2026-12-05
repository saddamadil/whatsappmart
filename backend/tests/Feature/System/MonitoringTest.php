<?php

namespace Tests\Feature\System;

use App\Models\User;
use App\Services\Monitoring\SystemMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(SystemMonitor::CACHE_KEY);
        Cache::forget(SystemMonitor::BACKUP_KEY);
        config(['monitoring.alert_webhook_url' => 'https://hooks.example.com/alert', 'monitoring.alert_email' => null]);
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        // No Horizon workers in tests (independent of any running on this machine).
        $this->mock(MasterSupervisorRepository::class, fn ($m) => $m->shouldReceive('all')->andReturn([]));
    }

    private function level(array $checks, string $key): string
    {
        return collect($checks)->firstWhere('key', $key)['level'];
    }

    public function test_alerts_once_when_a_problem_appears_and_once_when_it_clears(): void
    {
        $monitor = app(SystemMonitor::class);
        $checks = $monitor->run(); // no workers in tests, no backup, no number
        $this->assertSame('critical', $this->level($checks, 'workers'));
        $this->assertSame('warning', $this->level($checks, 'backup'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'CRITICAL: Queue workers'));

        $monitor->run(); // same problems: no repeat alert
        Http::assertSentCount(1);

        $monitor->markBackup();
        $checks = $monitor->run();
        $this->assertSame('ok', $this->level($checks, 'backup'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'RESOLVED: Backups'));
        $this->assertDatabaseHas('system_logs', ['event' => 'system.check_changed']);
    }

    public function test_detects_failed_jobs_and_stuck_webhooks(): void
    {
        DB::table('failed_jobs')->insert(['uuid' => 'u1', 'connection' => 'redis', 'queue' => 'whatsapp-send', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        DB::table('whatsapp_webhook_events')->insert(['event_hash' => str_repeat('b', 64), 'payload_json' => '{}', 'processing_status' => 'pending', 'created_at' => now()->subHour()]);
        $checks = app(SystemMonitor::class)->run();
        $this->assertSame('warning', $this->level($checks, 'failed_jobs'));
        $this->assertSame('warning', $this->level($checks, 'webhooks'));
    }

    public function test_status_endpoint_and_manual_check(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $this->getJson('/api/v1/system/status')->assertOk()->assertJsonPath('data.checks', []);
        $this->postJson('/api/v1/system/check')->assertOk()->assertJsonCount(10, 'data.checks')->assertJsonPath('data.alerts.webhook', true);
        $this->getJson('/api/v1/system/status')->assertOk()->assertJsonCount(10, 'data.checks');
        $this->artisan('system:backup-done')->assertSuccessful();
    }
}
